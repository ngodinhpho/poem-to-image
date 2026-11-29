"""
start_ai_server.py — Trình giám sát: chạy ai_server.py cùng máy và giữ cho nó luôn sống.

Việc nó làm (đặt vào Startup của Windows bằng install_autostart.bat là hệ thống tự chạy khi bạn đăng nhập):
  1. Chờ MySQL sẵn sàng (XAMPP khởi động MySQL chậm hơn Windows vài chục giây).
  2. Chạy ai_server.py, ghi nhật ký vào logs/ai_server.log.
  3. Nếu ai_server.py thoát/hỏng → tự chạy lại (chờ 5s, tăng dần tới 2 phút nếu hỏng liên tục).
     Riêng lỗi CẤU HÌNH (mã 2: thiếu GEMINI_API_KEYS, chưa import schema.sql, không nạp được bộ lọc an toàn...)
     thì dừng hẳn, vì chạy lại cũng vô ích: xem logs/ai_server.log để biết lý do.
  4. Tự sao lưu CSDL (backup_db.py) khi bản sao lưu mới nhất đã cũ hơn BACKUP_EVERY_HOURS.
  5. Chỉ cho phép MỘT trình giám sát chạy một lúc.

.env (tùy chọn):  AUTO_BACKUP=1 | BACKUP_EVERY_HOURS=24 | AI_SERVER_SCRIPT=ai_server.py
Dừng êm: Ctrl+C trong cửa sổ, hoặc chạy stop_ai_server.bat (tạo file logs/STOP). Đừng "End task" python.exe trong Task Manager:
          làm vậy worker đang chạy dở một ảnh sẽ bị cắt ngang.
"""
import logging
import logging.handlers
import os
import signal
import subprocess
import sys
import threading
import time
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(BASE_DIR))
from envfile import env_int, load_env  # noqa: E402

load_env(BASE_DIR)

LOG_DIR = BASE_DIR / "logs"
EXIT_FATAL = 2                       # khớp ai_server.EXIT_FATAL
STOP_GRACE_SECONDS = 25              # chờ worker dừng êm trước khi buộc tắt
HEALTHY_AFTER_SECONDS = 60           # chạy ổn định quá ngần này thì coi như lần chạy tốt (reset thời gian chờ)
BACKUP_CHECK_SECONDS = 600

log = logging.getLogger("supervisor")
stop = threading.Event()
STOP_FILE = LOG_DIR / "STOP"          # stop_ai_server.bat tạo file này → trình giám sát dừng êm worker rồi thoát


def stop_requested():
    """Có yêu cầu dừng (tín hiệu hoặc file logs/STOP) không."""
    if not stop.is_set() and STOP_FILE.exists():
        try:
            STOP_FILE.unlink()
        except OSError:
            pass
        log.info("Nhận yêu cầu dừng (file STOP).")
        stop.set()
    return stop.is_set()


def setup_logging():
    LOG_DIR.mkdir(exist_ok=True)
    try:
        ht = LOG_DIR / ".htaccess"
        if not ht.exists():
            ht.write_text("Require all denied\n", encoding="utf-8")
    except OSError:
        pass
    fmt = logging.Formatter("%(asctime)s [%(name)s] %(message)s", "%Y-%m-%d %H:%M:%S")
    root = logging.getLogger()
    root.setLevel(logging.INFO)
    fh = logging.handlers.RotatingFileHandler(LOG_DIR / "supervisor.log", maxBytes=1_000_000, backupCount=3, encoding="utf-8")
    fh.setFormatter(fmt)
    root.addHandler(fh)
    if sys.stderr is not None:                           # chạy ẩn (pythonw/VBS) thì không có console
        sh = logging.StreamHandler()
        sh.setFormatter(fmt)
        root.addHandler(sh)


def acquire_single_instance():
    """Khóa file ở mức hệ điều hành: tiến trình thứ hai thấy bị khóa và thoát. Khóa tự nhả khi tiến trình chết."""
    LOG_DIR.mkdir(exist_ok=True)
    f = open(LOG_DIR / "supervisor.lock", "a+")
    try:
        if os.name == "nt":
            import msvcrt
            f.seek(0)
            msvcrt.locking(f.fileno(), msvcrt.LK_NBLCK, 1)
        else:
            import fcntl
            fcntl.flock(f.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        f.close()
        return None
    return f


def db_ready():
    try:
        from jobdb import Db
        d = Db()
        d.close()
        return True
    except Exception as e:  # noqa: BLE001
        db_ready.last_error = str(e)
        return False


db_ready.last_error = ""


def wait_for_db():
    waited = 0
    while not stop_requested():
        if db_ready():
            if waited:
                log.info("MySQL đã sẵn sàng sau %d giây.", waited)
            return True
        if waited % 30 == 0:
            log.info("Đang chờ MySQL (bật MySQL trong XAMPP)... %s", db_ready.last_error[:120])
        stop.wait(5)
        waited += 5
    return False


def rotate_log(path, max_bytes=5_000_000, keep=3):
    try:
        if path.exists() and path.stat().st_size > max_bytes:
            for i in range(keep - 1, 0, -1):
                src = path.with_name(f"{path.name}.{i}")
                if src.exists():
                    src.replace(path.with_name(f"{path.name}.{i + 1}"))
            path.replace(path.with_name(path.name + ".1"))
    except OSError as e:
        log.warning("Không xoay vòng được %s: %s", path.name, e)


def maybe_backup():
    """Sao lưu nếu bản mới nhất đã quá hạn. Chạy trong tiến trình con để lỗi/treo không ảnh hưởng việc giám sát."""
    if os.environ.get("AUTO_BACKUP", "1") == "0":
        return
    every = max(1, env_int("BACKUP_EVERY_HOURS", 24))
    try:
        import backup_db
        age = backup_db.latest_backup_age_hours()
    except SystemExit as e:
        log.warning("Không kiểm tra được bản sao lưu: %s", e)
        return
    except Exception as e:  # noqa: BLE001
        log.warning("Không kiểm tra được bản sao lưu: %s", e)
        return
    if age is not None and age < every:
        return
    log.info("Sao lưu CSDL (%s) ...", "chưa có bản nào" if age is None else f"bản gần nhất cách đây {age:.0f} giờ")
    try:
        r = subprocess.run([sys.executable, str(BASE_DIR / "backup_db.py"), "--quiet"], cwd=str(BASE_DIR),
                           capture_output=True, text=True, timeout=3600)
        if r.returncode == 0:
            log.info("Sao lưu CSDL xong.")
        else:
            log.error("Sao lưu CSDL THẤT BẠI: %s", (r.stderr or r.stdout).strip()[:500])
    except Exception as e:  # noqa: BLE001
        log.error("Sao lưu CSDL lỗi: %s", e)


def stop_child(proc):
    """Dừng êm (Windows: CTRL_BREAK, Linux/macOS: SIGTERM), quá hạn thì buộc tắt."""
    if proc.poll() is not None:
        return
    try:
        if os.name == "nt":
            proc.send_signal(signal.CTRL_BREAK_EVENT)
        else:
            proc.terminate()
    except Exception as e:  # noqa: BLE001
        log.warning("Không gửi được tín hiệu dừng: %s", e)
    try:
        proc.wait(timeout=STOP_GRACE_SECONDS)
    except subprocess.TimeoutExpired:
        log.warning("Worker không dừng sau %ds → buộc tắt.", STOP_GRACE_SECONDS)
        proc.kill()
        proc.wait()


def run():
    script = os.environ.get("AI_SERVER_SCRIPT", "ai_server.py")
    out_path = LOG_DIR / "ai_server.log"
    quick_failures = 0
    while not stop_requested():
        if not wait_for_db():
            break
        rotate_log(out_path)
        kwargs = {"creationflags": subprocess.CREATE_NEW_PROCESS_GROUP} if os.name == "nt" else {}
        with open(out_path, "ab") as out:
            out.write(f"\n===== {time.strftime('%Y-%m-%d %H:%M:%S')} khởi động worker =====\n".encode("utf-8"))
            out.flush()
            log.info("Khởi động %s ...", script)
            env = dict(os.environ, PYTHONUNBUFFERED="1", PYTHONIOENCODING="utf-8")
            proc = subprocess.Popen([sys.executable, "-u", script], cwd=str(BASE_DIR), stdout=out, stderr=subprocess.STDOUT, env=env, **kwargs)
            started = time.time()
            last_backup_check = 0.0
            while proc.poll() is None and not stop_requested():
                if time.time() - last_backup_check > BACKUP_CHECK_SECONDS:
                    last_backup_check = time.time()
                    maybe_backup()
                stop.wait(3)
            if stop.is_set():
                log.info("Đang dừng worker ...")
                stop_child(proc)
                break
        code, ran = proc.returncode, time.time() - started
        if code == EXIT_FATAL:
            log.error("ai_server.py dừng vì lỗi cấu hình (mã %d). KHÔNG tự chạy lại. Xem %s rồi sửa .env/CSDL, sau đó chạy lại trình này.", code, out_path)
            return EXIT_FATAL
        quick_failures = 0 if ran >= HEALTHY_AFTER_SECONDS else quick_failures + 1
        delay = min(5 * 2 ** max(quick_failures - 1, 0), 120)        # 5s, 10s, 20s, ... tối đa 2 phút
        log.warning("ai_server.py thoát (mã %s) sau %.0f giây. Chạy lại sau %d giây.", code, ran, delay)
        for _ in range(delay):            # chờ từng giây để nhận yêu cầu dừng ngay
            if stop_requested():
                break
            time.sleep(1)
    return 0


def main():
    setup_logging()
    lock = acquire_single_instance()
    if lock is None:
        log.error("Đã có một trình giám sát khác đang chạy — thoát.")
        return 1

    def _stop(*_):
        stop.set()
    for name in ("SIGINT", "SIGTERM", "SIGBREAK"):
        sig = getattr(signal, name, None)
        if sig is not None:
            try:
                signal.signal(sig, _stop)
            except (ValueError, OSError):
                pass
    try:
        STOP_FILE.unlink()                # bỏ file STOP còn sót từ lần trước
    except OSError:
        pass
    log.info("Trình giám sát THOVIET bắt đầu (PID %d).", os.getpid())
    code = run()
    log.info("Trình giám sát kết thúc.")
    return code


if __name__ == "__main__":
    sys.exit(main())

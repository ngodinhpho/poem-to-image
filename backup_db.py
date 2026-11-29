"""
backup_db.py — Sao lưu / khôi phục CSDL THOVIET bằng mysqldump (có sẵn trong XAMPP).

  python backup_db.py                    sao lưu ngay  →  backups/thoviet_YYYYmmdd_HHMMSS.sql.gz
  python backup_db.py --with-images      kèm một file .zip chứa thư mục outputs/ (ảnh)
  python backup_db.py --list             liệt kê các bản sao lưu
  python backup_db.py --restore FILE     khôi phục từ một bản sao lưu (GHI ĐÈ dữ liệu hiện tại; tự sao lưu trước khi ghi đè)

Cấu hình (.env, tùy chọn):
  BACKUP_DIR=...           thư mục lưu (mặc định: backups/ cạnh file này). NÊN đặt NGOÀI htdocs, tốt nhất là ổ đĩa khác/USB/đám mây.
  BACKUP_KEEP=14           giữ bao nhiêu bản mới nhất (bản cũ hơn tự xóa)
  MYSQLDUMP_PATH=...       đường dẫn mysqldump nếu không tự tìm thấy (XAMPP Windows: C:\\xampp\\mysql\\bin\\mysqldump.exe)
  MYSQL_PATH=...           đường dẫn mysql (chỉ dùng khi khôi phục)
Kết nối CSDL dùng chung DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS/DB_SOCKET với phần còn lại của hệ thống.

Mật khẩu CSDL được đưa cho mysqldump qua file tạm (quyền 600), KHÔNG nằm trên dòng lệnh (người khác không xem được bằng danh sách tiến trình).
Bản sao lưu chứa mật khẩu đã băm và email của người dùng: giữ nó ở nơi riêng tư.
"""
import argparse
import gzip
import os
import shutil
import subprocess
import sys
import tempfile
import time
import zipfile
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent
from envfile import env_int, load_env  # noqa: E402

load_env(BASE_DIR)

PREFIX = "thoviet_"            # bản sao lưu thường: thoviet_*.sql.gz  (được dọn theo BACKUP_KEEP)
IGNORED_TABLES = ("login_attempts",)   # bảng chỉ chứa nhật ký đăng nhập tạm thời, không cần sao lưu


def backup_dir():
    d = Path(os.environ.get("BACKUP_DIR") or (BASE_DIR / "backups")).expanduser()
    d.mkdir(parents=True, exist_ok=True)
    # Phòng khi thư mục nằm trong htdocs: cấm tải trực tiếp qua web (Apache). Vô hại nếu nằm ngoài.
    try:
        ht = d / ".htaccess"
        if not ht.exists():
            ht.write_text("Require all denied\n", encoding="utf-8")
    except OSError:
        pass
    return d


def find_tool(name, env_var):
    """Tìm mysqldump/mysql: biến môi trường → PATH → các thư mục XAMPP quen thuộc."""
    given = os.environ.get(env_var)
    if given:
        if Path(given).is_file():
            return given
        sys.exit(f"LỖI: {env_var}={given} không tồn tại.")
    found = shutil.which(name)
    if found:
        return found
    exe = name + (".exe" if os.name == "nt" else "")
    for root in (r"C:\xampp\mysql\bin", r"D:\xampp\mysql\bin", "/opt/lampp/bin", "/Applications/XAMPP/xamppfiles/bin",
                 "/usr/local/mysql/bin", "/usr/bin"):
        cand = Path(root) / exe
        if cand.is_file():
            return str(cand)
    sys.exit(f"LỖI: không tìm thấy `{name}`. Đặt đường dẫn đầy đủ vào {env_var} trong .env "
             f"(XAMPP Windows: C:\\xampp\\mysql\\bin\\{exe}).")


def _cnf_quote(v):
    return '"' + str(v).replace("\\", "\\\\").replace('"', '\\"') + '"'


def write_defaults_file():
    """File tùy chọn tạm cho mysqldump/mysql (--defaults-extra-file), quyền 600. Trả về đường dẫn; người gọi phải xóa."""
    lines = ["[client]",
             f"user={_cnf_quote(os.environ.get('DB_USER', 'root'))}",
             f"password={_cnf_quote(os.environ.get('DB_PASS', ''))}"]
    sock = os.environ.get("DB_SOCKET")
    if sock:
        lines.append(f"socket={_cnf_quote(sock)}")
    else:
        lines += [f"host={_cnf_quote(os.environ.get('DB_HOST', 'localhost'))}",
                  f"port={env_int('DB_PORT', 3306)}"]
    fd, path = tempfile.mkstemp(prefix="thoviet_", suffix=".cnf")
    try:
        os.chmod(path, 0o600)
    except OSError:
        pass
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        f.write("\n".join(lines) + "\n")
    return path


def list_backups(directory=None):
    d = directory or backup_dir()
    return sorted(d.glob(PREFIX + "*.sql.gz"), key=lambda p: p.stat().st_mtime, reverse=True)


def latest_backup_age_hours(directory=None):
    """Số giờ kể từ bản sao lưu gần nhất; None nếu chưa có bản nào."""
    files = list_backups(directory)
    return None if not files else (time.time() - files[0].stat().st_mtime) / 3600


def prune(directory, keep):
    """Giữ `keep` bản thường mới nhất (và `keep` bản ảnh mới nhất); xóa phần còn lại."""
    removed = []
    for pattern in (PREFIX + "*.sql.gz", PREFIX + "images_*.zip"):
        files = sorted(directory.glob(pattern), key=lambda p: p.stat().st_mtime, reverse=True)
        for old in files[max(keep, 1):]:
            try:
                old.unlink()
                removed.append(old.name)
            except OSError:
                pass
    return removed


def do_backup(prefix=PREFIX, with_images=False, keep=None, quiet=False):
    """Sao lưu CSDL; trả về Path của file .sql.gz. Ném RuntimeError nếu thất bại (không để lại file hỏng)."""
    say = (lambda *a: None) if quiet else print
    db = os.environ.get("DB_NAME", "thoviet_db")
    directory = backup_dir()
    tool = find_tool("mysqldump", "MYSQLDUMP_PATH")
    stamp = time.strftime("%Y%m%d_%H%M%S")
    final = directory / f"{prefix}{stamp}.sql.gz"
    part = final.with_suffix(final.suffix + ".part")

    cnf = write_defaults_file()
    try:
        cmd = [tool, f"--defaults-extra-file={cnf}",            # phải là tham số ĐẦU TIÊN
               "--single-transaction", "--quick", "--routines", "--triggers", "--default-character-set=utf8mb4",
               *[f"--ignore-table={db}.{t}" for t in IGNORED_TABLES], "--databases", db]
        say(f"Đang sao lưu CSDL `{db}` ...")
        t0 = time.time()
        tail = b""
        with open(os.devnull, "rb") as devnull:
            proc = subprocess.Popen(cmd, stdin=devnull, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            try:
                with gzip.open(part, "wb", compresslevel=6) as gz:
                    for chunk in iter(lambda: proc.stdout.read(1 << 20), b""):
                        gz.write(chunk)
                        tail = (tail + chunk)[-400:]
                err = proc.stderr.read().decode("utf-8", "replace").strip()
                code = proc.wait()
            except BaseException:
                proc.kill()
                raise
        # mysqldump kết thúc êm sẽ có dòng "-- Dump completed" ở cuối; thiếu nghĩa là file bị cắt dở.
        if code != 0 or b"Dump completed" not in tail:
            raise RuntimeError(f"mysqldump thất bại (mã {code}): {err or 'không có thông báo'}")
        os.replace(part, final)
    except BaseException:
        try:
            part.unlink()
        except OSError:
            pass
        raise
    finally:
        try:
            os.unlink(cnf)
        except OSError:
            pass

    size = final.stat().st_size / 1024
    say(f"Xong: {final}  ({size:,.0f} KB, {time.time() - t0:.1f} giây)")

    if with_images:
        out = BASE_DIR / "outputs"
        zpath = directory / f"{PREFIX}images_{stamp}.zip"
        if out.is_dir():
            say("Đang nén thư mục ảnh outputs/ ...")
            with zipfile.ZipFile(zpath, "w", zipfile.ZIP_STORED) as z:     # PNG đã nén sẵn, không nén thêm cho nhanh
                for f in sorted(out.rglob("*")):
                    if f.is_file():
                        z.write(f, f.relative_to(BASE_DIR).as_posix())
            say(f"Xong: {zpath}  ({zpath.stat().st_size / 1048576:,.1f} MB)")
        else:
            say("Không có thư mục outputs/ để sao lưu ảnh.")

    if prefix == PREFIX:
        removed = prune(directory, keep if keep is not None else env_int("BACKUP_KEEP", 14))
        if removed:
            say(f"Đã xóa {len(removed)} bản sao lưu cũ (giữ bản mới nhất).")
    return final


def do_restore(path, assume_yes=False):
    src = Path(path)
    if not src.is_file():
        sys.exit(f"LỖI: không thấy file {src}")
    db = os.environ.get("DB_NAME", "thoviet_db")
    if not assume_yes:
        print(f"CẢNH BÁO: sẽ GHI ĐÈ toàn bộ dữ liệu trong CSDL `{db}` bằng nội dung của\n  {src}\n"
              "Hãy TẮT ai_server.py trước. Hệ thống sẽ tự sao lưu hiện trạng vào file prerestore_*.sql.gz trước khi ghi đè.")
        if input("Gõ YES để tiếp tục: ").strip() != "YES":
            sys.exit("Đã hủy.")
    mysql = find_tool("mysql", "MYSQL_PATH")
    safety = do_backup(prefix="prerestore_", quiet=False)
    print(f"Đã lưu hiện trạng vào {safety.name} (dùng nó để quay lại nếu cần).")

    cnf = write_defaults_file()
    try:
        opener = gzip.open if src.suffix == ".gz" else open
        proc = subprocess.Popen([mysql, f"--defaults-extra-file={cnf}", "--default-character-set=utf8mb4"],
                                stdin=subprocess.PIPE, stderr=subprocess.PIPE)
        with opener(src, "rb") as f:
            for chunk in iter(lambda: f.read(1 << 20), b""):
                proc.stdin.write(chunk)
        proc.stdin.close()
        err = proc.stderr.read().decode("utf-8", "replace").strip()
        code = proc.wait()
    finally:
        try:
            os.unlink(cnf)
        except OSError:
            pass
    if code != 0:
        sys.exit(f"LỖI khi khôi phục (mã {code}): {err}\nCSDL có thể đang ở trạng thái dở dang; khôi phục lại từ {safety.name}.")
    print("Khôi phục xong. Bật lại ai_server.py. (Ảnh trong outputs/ không nằm trong file .sql.gz: chép lại từ bản zip nếu cần.)")


def main(argv=None):
    ap = argparse.ArgumentParser(description="Sao lưu / khôi phục CSDL THOVIET")
    ap.add_argument("--with-images", action="store_true", help="kèm file .zip thư mục outputs/")
    ap.add_argument("--keep", type=int, default=None, help="số bản giữ lại (mặc định BACKUP_KEEP hoặc 14)")
    ap.add_argument("--list", action="store_true", help="liệt kê các bản sao lưu")
    ap.add_argument("--restore", metavar="FILE", help="khôi phục từ file .sql.gz")
    ap.add_argument("--yes", action="store_true", help="không hỏi xác nhận khi khôi phục")
    ap.add_argument("--quiet", action="store_true", help="chỉ in lỗi (dùng khi chạy tự động)")
    a = ap.parse_args(argv)

    if a.list:
        files = list_backups()
        if not files:
            print(f"Chưa có bản sao lưu nào trong {backup_dir()}")
        for f in files:
            print(f"{time.strftime('%Y-%m-%d %H:%M', time.localtime(f.stat().st_mtime))}  {f.stat().st_size / 1024:>9,.0f} KB  {f.name}")
        return 0
    if a.restore:
        do_restore(a.restore, a.yes)
        return 0
    try:
        do_backup(with_images=a.with_images, keep=a.keep, quiet=a.quiet)
    except (RuntimeError, OSError) as e:
        print(f"LỖI sao lưu: {e}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())

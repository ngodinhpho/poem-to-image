"""
THOVIET — Worker sinh ảnh từ thơ Việt Nam (chạy nền, lấy việc từ hàng đợi trong CSDL).

Chạy:  python ai_server.py     (cấu hình trong file .env, xem .env.example)

Luồng:
  Trình duyệt ─► generate.php ─► (ghi 1 dòng vào bảng `jobs`, trạng thái 'queued')           [PHP chỉ xếp hàng]
  ai_server.py (vòng lặp này) lấy job cũ nhất ─► chạy 4 bước ─► ghi ảnh vào `images`, job = 'done'
      1. prompt_engine.analyze_poem()   Gemini đọc thơ → JSON có cấu trúc
      2. prompt_engine.build_prompts()  ghép prompt dương/âm ≤ 75 token
      3. Stable Diffusion (DreamShaper 8) sinh ảnh
      4. Chỉ khi thơ có người: sửa mặt bằng img2img; tùy chọn: Real-ESRGAN 2x, chấm điểm CLIP
  Trình duyệt hỏi job_status.php để biết đang ở bước nào. Đóng tab/tải lại trang không làm mất job.

Vì sao dùng hàng đợi trong CSDL thay vì gọi trực tiếp:
  - Bấm "Tạo ảnh" rồi đóng tab hay mất mạng, ảnh vẫn được tạo và lưu.
  - Hiện được vị trí trong hàng đợi, biết khi nào AI server đang tắt (nhịp tim ở bảng worker_status).
  - Mọi lần tạo (kể cả lỗi) đều có dấu vết trong CSDL → phục vụ thống kê và đánh giá.
"""
import json
import logging
import os
import random
import sys
import threading
import time
import uuid
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent

try:
    from dotenv import load_dotenv
    load_dotenv(BASE_DIR / ".env")
except ImportError:
    pass  # không có python-dotenv thì đọc biến môi trường hệ thống

import numpy as np
import torch
from PIL import Image
from diffusers import (DPMSolverMultistepScheduler, StableDiffusionImg2ImgPipeline,
                       StableDiffusionPipeline)

import prompt_engine as pe
from moderation import JobError, ModerationBlock, SafetyFilter, record_block   # JobError xuất lại để benchmark.py dùng ai.JobError

if sys.platform == "win32":
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")

logging.basicConfig(level=logging.INFO, format="%(asctime)s [%(name)s] %(message)s", datefmt="%H:%M:%S")
log = logging.getLogger("thoviet")


# ══════════════════════════════════════════════════
#  CẤU HÌNH (đọc từ .env)
# ══════════════════════════════════════════════════

def _env_int(name, default):
    try:
        return int(os.environ.get(name, default))
    except ValueError:
        return default

def _env_float(name, default):
    try:
        return float(os.environ.get(name, default))
    except ValueError:
        return default

MODEL_ID        = os.environ.get("SD_MODEL_ID", "Lykon/dreamshaper-8")
GEMINI_KEYS     = [k.strip() for k in os.environ.get("GEMINI_API_KEYS", "").split(",") if k.strip()]
OUTPUT_DIR      = BASE_DIR / "outputs"

STEPS           = _env_int("SD_STEPS", 24)                   # DPM++ Karras 20–25 bước đã đủ đẹp
GUIDANCE        = _env_float("SD_GUIDANCE", 7.0)             # DreamShaper 8 hợp khoảng 5–8
WIDTH, HEIGHT   = _env_int("SD_WIDTH", 768), _env_int("SD_HEIGHT", 512)
ENABLE_UPSCALE  = os.environ.get("ENABLE_UPSCALE", "1") == "1"
ENABLE_CLIP     = os.environ.get("ENABLE_CLIP", "0") == "1"  # chấm điểm CLIP sau mỗi ảnh (cần sentence-transformers)
LOW_VRAM        = os.environ.get("LOW_VRAM", "0") == "1"     # chỉ bật nếu bị tràn VRAM (làm ảnh chậm hơn)
MAX_POEM_CHARS  = 800
POLL_SECONDS    = 1.0                                        # chu kỳ hỏi hàng đợi khi rảnh
HEARTBEAT_SECONDS = 5.0                                      # chu kỳ báo "còn sống"

SAFETY_ENABLED  = os.environ.get("SAFETY_CHECKER", "1") != "0"   # bộ lọc ảnh không phù hợp; BẬT mặc định (không khuyến nghị tắt)
SAFETY_REPO     = os.environ.get("SAFETY_MODEL_ID", SafetyFilter.DEFAULT_REPO)

# Mã thoát cho trình giám sát (start_ai_server.py): 2 = lỗi cấu hình, chạy lại cũng vô ích → không tự khởi động lại.
EXIT_FATAL = 2


def fatal(message):
    print(message, file=sys.stderr)
    sys.exit(EXIT_FATAL)


if not GEMINI_KEYS:
    fatal("LỖI: chưa có GEMINI_API_KEYS. Copy .env.example thành .env rồi điền key (cách nhau bằng dấu phẩy).")

rotator = pe.GeminiRotator(GEMINI_KEYS)


# ══════════════════════════════════════════════════
#  STABLE DIFFUSION
# ══════════════════════════════════════════════════

device = "cuda" if torch.cuda.is_available() else "cpu"
dtype  = torch.float16 if device == "cuda" else torch.float32
vram_gb = torch.cuda.get_device_properties(0).total_memory / 1e9 if device == "cuda" else 0
log.info("Thiết bị: %s%s", device.upper(), f" | {torch.cuda.get_device_name(0)} | VRAM {vram_gb:.1f}GB" if vram_gb else " (chậm)")

log.info("Đang tải %s ...", MODEL_ID)
# Pipeline tự nó không chạy safety checker (safety_checker=None): ta chạy bộ lọc RIÊNG bên dưới trên CPU, vì
#  - đặt trên GPU tốn thêm ~1GB VRAM (card 6GB rất chật),
#  - tự gọi thì kiểm soát được: thử lại seed khác, và không để mảng đen "dán" lên mặt khi sửa mặt.
pipe = StableDiffusionPipeline.from_pretrained(
    MODEL_ID, torch_dtype=dtype, safety_checker=None, requires_safety_checker=False)
pipe.scheduler = DPMSolverMultistepScheduler.from_config(
    pipe.scheduler.config, use_karras_sigmas=True, algorithm_type="dpmsolver++")
# Đưa model lên GPU ở đúng kiểu số (fp16 trên GPU: nhỏ một nửa và nhanh hơn nhiều so với fp32).
pipe = pipe.to(device, dtype)
# CẢNH BÁO — nguyên nhân thật khiến model từng chạy fp32 (VRAM đầy, 170 giây/ảnh): from_pipe() MẶC ĐỊNH ép dtype = float32
# rồi gọi .to(dtype) ở cuối. Hai pipeline dùng CHUNG trọng số nên lệnh đó đổi luôn UNet/VAE của `pipe` về fp32.
# Phải truyền dtype cho from_pipe.
pipe_img2img = StableDiffusionImg2ImgPipeline.from_pipe(pipe, torch_dtype=dtype)   # dùng chung trọng số, không tốn thêm VRAM
if getattr(getattr(pipe, "unet", None), "dtype", dtype) != dtype:
    # Lưới an toàn: phiên bản diffusers nào đó vẫn đổi dtype thì ép lại (hai pipeline dùng chung nên chỉ cần làm một lần).
    log.warning("from_pipe đã đổi dtype của model → ép lại %s.", dtype)
    pipe = pipe.to(device, dtype)

# Attention slicing thay bộ attention nhanh của torch 2 bằng bản chậm hơn → mặc định TẮT.
# SD1.5 fp16 ở 768x512 vừa đủ trong 6GB; nếu hết VRAM thật thì code tự lùi xuống 512x512 (xem run_sd).
if device == "cuda" and LOW_VRAM:
    pipe.enable_attention_slicing()
    pipe.vae.enable_slicing()
    log.info("LOW_VRAM=1: bật attention/VAE slicing.")

if device == "cuda":
    unet_dtype = getattr(getattr(pipe, "unet", None), "dtype", None)
    free_b, total_b = torch.cuda.mem_get_info()
    log.info("CHẨN ĐOÁN | torch %s | CUDA %s | UNet dtype=%s | model chiếm %.1fGB | VRAM còn trống %.1fGB / %.1fGB",
             torch.__version__, torch.version.cuda, unet_dtype, torch.cuda.memory_allocated() / 1e9,
             free_b / 1e9, total_b / 1e9)
    if unet_dtype != torch.float16:
        log.warning("CẢNH BÁO: model KHÔNG chạy fp16 (dtype=%s) → chậm và tốn gấp đôi VRAM.", unet_dtype)
    if free_b / 1e9 < 1.5:
        log.warning("CẢNH BÁO: sau khi nạp model VRAM chỉ còn %.1fGB. Khi đầy, Windows tràn sang RAM hệ thống "
                    "và mỗi bước sinh ảnh chậm gấp nhiều lần. Hãy đóng trình duyệt/ứng dụng dùng GPU rồi chạy lại.", free_b / 1e9)

def check_face_detector():
    """Bước sửa mặt cần cv2.CascadeClassifier + file haarcascade_*.xml. OpenCV 5.x đã bỏ cả hai → báo ngay khi khởi động
    (nếu không, lỗi chỉ hiện lúc đã có việc và bị nuốt: ảnh vẫn ra nhưng mặt không được sửa)."""
    try:
        import cv2
    except ImportError as e:
        log.warning("Chưa cài OpenCV (%s) → bước sửa mặt sẽ bị bỏ qua. Cài: pip install \"opencv-python-headless<5\"", e)
        return
    cascade = getattr(getattr(cv2, "data", None), "haarcascades", None)
    xml = Path(cascade) / "haarcascade_frontalface_default.xml" if cascade else None
    if not hasattr(cv2, "CascadeClassifier") or xml is None or not xml.is_file():
        log.warning("OpenCV %s KHÔNG có bộ nhận diện mặt Haar (OpenCV 5.x đã bỏ) → bước SỬA MẶT sẽ bị bỏ qua, mặt người dễ méo. "
                    "Sửa: pip uninstall -y opencv-python-headless && pip install \"opencv-python-headless<5\"", cv2.__version__)
    else:
        log.info("OpenCV %s: bộ nhận diện mặt sẵn sàng.", cv2.__version__)


check_face_detector()

OUTPUT_DIR.mkdir(exist_ok=True)

safety = None
if SAFETY_ENABLED:
    log.info("Đang tải bộ lọc ảnh an toàn (%s, chạy trên CPU) ...", SAFETY_REPO)
    try:
        safety = SafetyFilter.load(SAFETY_REPO)
    except Exception as e:  # noqa: BLE001 — không có bộ lọc thì KHÔNG chạy (fail-closed)
        fatal(f"LỖI: không nạp được bộ lọc ảnh an toàn: {e}\n"
              "Kiểm tra kết nối mạng lần đầu (tải ~1GB), hoặc đặt SAFETY_CHECKER=0 trong .env để tắt (KHÔNG khuyến nghị).")
    log.info("Bộ lọc ảnh an toàn: BẬT.")
else:
    log.warning("SAFETY_CHECKER=0: bộ lọc ảnh an toàn đang TẮT — ảnh không được kiểm duyệt.")


def image_is_unsafe(img):
    """True nếu ảnh bị bộ lọc gắn cờ. Không kiểm tra được (lỗi) thì coi là không an toàn: fail-closed."""
    if safety is None:
        return False
    try:
        return safety.is_unsafe(img)
    except Exception as e:  # noqa: BLE001
        log.error("Bộ lọc ảnh lỗi → chặn ảnh cho an toàn: %s", e)
        return True


def count_tokens(text):
    """Đếm token CLIP thật bằng tokenizer của model (không tính BOS/EOS)."""
    return len(pipe.tokenizer(text, add_special_tokens=False).input_ids)


# ══════════════════════════════════════════════════
#  SỬA MẶT (chỉ chạy khi thơ có nhân vật)
# ══════════════════════════════════════════════════

def _feather_mask(w, h, f=15):
    f = min(f, w // 2, h // 2)
    ramp_y = np.minimum(np.arange(h), np.arange(h)[::-1]).clip(0, f) / max(f, 1)
    ramp_x = np.minimum(np.arange(w), np.arange(w)[::-1]).clip(0, f) / max(f, 1)
    return Image.fromarray((np.outer(ramp_y, ramp_x) * 255).astype(np.uint8), "L")


def _dedupe_boxes(boxes, iou_thresh=0.3):
    """Loại các hộp chồng nhau (Haar frontal + profile hay trả trùng)."""
    keep = []
    for x, y, w, h in sorted(boxes, key=lambda b: -b[2] * b[3]):
        dup = False
        for kx, ky, kw, kh in keep:
            ix = max(0, min(x + w, kx + kw) - max(x, kx))
            iy = max(0, min(y + h, ky + kh) - max(y, ky))
            inter = ix * iy
            if inter / (w * h + kw * kh - inter + 1e-6) > iou_thresh:
                dup = True
                break
        if not dup:
            keep.append((x, y, w, h))
    return keep


def refine_faces(img, style_words):
    """Phát hiện mặt (Haar) → img2img từng mặt ở độ phân giải cao → dán lại có làm mờ viền.
    Không thấy mặt thì giữ nguyên ảnh (bản cũ chạy GFPGAN toàn ảnh, tốn thời gian mà không có lợi)."""
    try:
        import cv2
        gray = cv2.cvtColor(np.array(img.convert("RGB")), cv2.COLOR_RGB2GRAY)
        boxes = []
        for name in ("haarcascade_frontalface_default.xml", "haarcascade_profileface.xml"):
            cas = cv2.CascadeClassifier(cv2.data.haarcascades + name)
            # minNeighbors=5 (bản cũ: 3) → bớt nhận nhầm mặt trăng/hoa sen thành khuôn mặt
            boxes += [tuple(b) for b in cas.detectMultiScale(gray, 1.1, 5, minSize=(24, 24)).tolist()]
        boxes = _dedupe_boxes(boxes)
        if not boxes:
            log.info("Không thấy khuôn mặt → bỏ qua bước sửa mặt.")
            return img

        log.info("Sửa %d khuôn mặt.", len(boxes))
        result, (iw, ih) = img.copy(), img.size
        for fx, fy, fw, fh in boxes:
            pad = 0.6 if fw < 60 else 0.4
            px, py = int(fw * pad), int(fh * pad)
            x1, y1, x2, y2 = max(0, fx - px), max(0, fy - py), min(iw, fx + fw + px), min(ih, fy + fh + py)
            crop = img.crop((x1, y1, x2, y2))
            cw, ch = crop.size
            scale = max(512 / cw, 512 / ch, 1.0)
            big = crop.resize((int(cw * scale) // 8 * 8, int(ch * scale) // 8 * 8), Image.LANCZOS)
            with torch.inference_mode():
                fixed = pipe_img2img(
                    prompt=f"detailed Vietnamese face, Southeast Asian features, symmetrical eyes, clear skin, {style_words}",
                    negative_prompt="deformed face, extra eyes, blurry, low quality, western face, photo",
                    image=big, strength=0.55 if fw < 60 else 0.40,
                    guidance_scale=7.0, num_inference_steps=25,
                ).images[0]
            result.paste(fixed.resize((cw, ch), Image.LANCZOS), (x1, y1), _feather_mask(cw, ch))
        if image_is_unsafe(result):          # ảnh đã sửa mặt mà bị gắn cờ → giữ ảnh gốc (đã qua kiểm tra)
            log.warning("Ảnh sau khi sửa mặt bị bộ lọc gắn cờ → dùng ảnh trước khi sửa mặt.")
            return img
        return result
    except Exception as e:  # noqa: BLE001 — hậu xử lý lỗi thì vẫn trả ảnh gốc
        log.warning("Sửa mặt lỗi, giữ ảnh gốc: %s", e)
        return img


# ══════════════════════════════════════════════════
#  UPSCALE (tùy chọn — cần: pip install realesrgan basicsr)
# ══════════════════════════════════════════════════

_upscaler = None
_upscaler_tried = False

def _get_upscaler():
    global _upscaler, _upscaler_tried
    if _upscaler_tried:
        return _upscaler
    _upscaler_tried = True
    if not ENABLE_UPSCALE or device != "cuda":
        return None
    try:
        from basicsr.archs.rrdbnet_arch import RRDBNet
        from realesrgan import RealESRGANer
        _upscaler = RealESRGANer(
            scale=2, model_path="https://github.com/xinntao/Real-ESRGAN/releases/download/v0.2.1/RealESRGAN_x2plus.pth",
            model=RRDBNet(num_in_ch=3, num_out_ch=3, num_feat=64, num_block=23, num_grow_ch=32, scale=2),
            tile=400, tile_pad=10, pre_pad=0, half=True)
        log.info("Real-ESRGAN sẵn sàng.")
    except Exception as e:  # noqa: BLE001
        log.warning("Không dùng được Real-ESRGAN (%s) → giữ nguyên độ phân giải.", e)
    return _upscaler


def upscale_2x(img):
    """Phóng to bằng Real-ESRGAN; không có thì trả ảnh gốc (không dùng Lanczos: chỉ làm file nặng gấp 4, không thêm chi tiết)."""
    up = _get_upscaler()
    if not up:
        return img
    try:
        import cv2
        out, _ = up.enhance(cv2.cvtColor(np.array(img.convert("RGB")), cv2.COLOR_RGB2BGR), outscale=2)
        return Image.fromarray(cv2.cvtColor(out, cv2.COLOR_BGR2RGB))
    except Exception as e:  # noqa: BLE001
        log.warning("Upscale lỗi, giữ ảnh gốc: %s", e)
        return img


# ══════════════════════════════════════════════════
#  SINH ẢNH TỪ THƠ (dùng chung cho worker và benchmark.py)
# ══════════════════════════════════════════════════

def run_sd(positive, negative, seed, on_step=None):
    """Sinh ảnh; hết VRAM thì thử lại ở 512x512. on_step(bước_hiện_tại, tổng_bước) để báo tiến trình."""
    for (w, h, steps) in ((WIDTH, HEIGHT, STEPS), (512, 512, 25)):
        try:
            gen = torch.Generator(device=device).manual_seed(seed)
            kwargs = dict(prompt=positive, negative_prompt=negative, width=w, height=h,
                          num_inference_steps=steps, guidance_scale=GUIDANCE, generator=gen)
            if on_step:
                on_step(0, steps)

                def _cb(_pipe, i, _t, cb_kwargs):
                    on_step(i + 1, steps)
                    return cb_kwargs
                kwargs["callback_on_step_end"] = _cb
            t = time.time()
            with torch.inference_mode():
                try:
                    img = pipe(**kwargs).images[0]
                except TypeError as e:
                    # diffusers quá cũ không có callback_on_step_end → vẫn sinh ảnh, chỉ mất bước chạy chi tiết
                    if "callback_on_step_end" not in str(e):
                        raise
                    kwargs.pop("callback_on_step_end")
                    img = pipe(**kwargs).images[0]
            dt = time.time() - t
            log.info("SD %dx%d, %d bước: %.1fs (%.2f giây/bước)", w, h, steps, dt, dt / steps)
            return img
        except RuntimeError as e:
            if "out of memory" not in str(e).lower() or (w, h) == (512, 512):
                raise
            log.warning("Hết VRAM ở %dx%d → thử 512x512.", w, h)
            torch.cuda.empty_cache()


def generate_image(poem, seed=None, on_stage=None, info=None, style=None):
    """Thơ → ảnh. on_stage(stage, step=0, total=0) báo giai đoạn: reading → drawing → faces → finishing.
    info: kết quả phân tích Gemini đã có sẵn (benchmark dùng để giữ nguyên cách hiểu giữa các lần chạy).
    style: phong cách người dùng chọn (khóa trong pe.STYLES); không hợp lệ/để trống thì dùng thể loại do AI chọn.
    Trả về dict: image, info, positive, negative, seed, timings, seconds. Ném JobError nếu không làm được."""
    stage = on_stage or (lambda *a, **k: None)
    poem = (poem or "").strip()
    if not poem:
        raise JobError("Thiếu nội dung thơ.")
    if len(poem) > MAX_POEM_CHARS:
        raise JobError(f"Thơ quá dài (tối đa {MAX_POEM_CHARS} ký tự).")

    t0 = time.time()
    timings = {}
    log.info("Thơ: %s", poem.replace("\n", " / ")[:120])

    # 1) Gemini đọc thơ
    stage("reading")
    if info is None:
        info = pe.analyze_poem(poem, rotator)
    timings["gemini"] = round(time.time() - t0, 1)
    if not info:
        raise JobError("Không phân tích được bài thơ (hết quota Gemini hoặc lỗi mạng). Thử lại sau ít phút.")
    if info.get("blocked"):        # Gemini gắn cờ thơ không phù hợp → dừng ngay, không vẽ
        raise ModerationBlock(info.get("block_category", "other"), info.get("block_source", "gemini"))
    if style in pe.STYLES and style != info["genre"]:
        log.info("Người dùng chọn phong cách '%s' (AI đề xuất '%s').", style, info["genre"])
        info = dict(info, genre=style)    # sao chép: không làm hỏng dữ liệu cache dùng chung của benchmark

    # 2) Ghép prompt trong ngân sách 75 token (đếm bằng tokenizer thật)
    positive, negative, meta = pe.build_prompts(info, count_tokens)
    log.info("Prompt (%d token): %s", meta["positive_tokens"], positive)
    log.info("Negative (%d token): %s", meta["negative_tokens"], negative)

    # 3-4) Vẽ → (sửa mặt nếu có người) → (upscale)
    fixed_seed = seed not in (None, "")
    seed = int(seed) % 2**31 if fixed_seed else random.randint(0, 2**31 - 1)
    t = time.time()
    # Bộ lọc ảnh hay báo nhầm với tranh nghệ thuật: seed ngẫu nhiên thì cho vẽ lại MỘT lần với seed khác;
    # người dùng đã chốt seed thì chỉ một lần (đổi seed là đổi bố cục, không phải "thử lại").
    safety_secs = 0.0
    for attempt in range(1 if fixed_seed else 2):
        image = run_sd(positive, negative, seed, on_step=lambda i, n: stage("drawing", i, n))
        t_safe = time.time()
        unsafe = image_is_unsafe(image)
        safety_secs += time.time() - t_safe
        if not unsafe:
            break
        log.warning("Ảnh seed=%d bị bộ lọc an toàn gắn cờ (lần %d).", seed, attempt + 1)
        if not fixed_seed and attempt == 0:
            seed = random.randint(0, 2**31 - 1)
    else:
        raise ModerationBlock("nsfw", "safety")
    timings["safety"] = round(safety_secs, 1)
    timings["sd"] = round(time.time() - t - safety_secs, 1)
    if info["characters"]:
        stage("faces")
        t = time.time()
        image = refine_faces(image, pe.STYLES[info["genre"]][0].split(",")[0])
        timings["face"] = round(time.time() - t, 1)
    stage("finishing")
    t = time.time()
    image = upscale_2x(image)
    timings["upscale"] = round(time.time() - t, 1)
    if device == "cuda":
        torch.cuda.empty_cache()   # trả lại VRAM mà PyTorch đang giữ lại sau mỗi ảnh

    return {"image": image, "info": info, "positive": positive, "negative": negative, "seed": seed,
            "timings": timings, "seconds": round(time.time() - t0, 1)}


# ══════════════════════════════════════════════════
#  WORKER: LẤY VIỆC TỪ BẢNG `jobs`
# ══════════════════════════════════════════════════

def check_schema(db):
    """Báo lỗi rõ ràng nếu quên import schema.sql."""
    for table in ("jobs", "worker_status", "images"):
        try:
            db.fetchone(f"SELECT 1 FROM {table} LIMIT 1")
        except Exception as e:  # noqa: BLE001
            fatal(f"LỖI: không đọc được bảng `{table}` ({e}).\nHãy import lại schema.sql vào CSDL (phpMyAdmin → Import).")


def worker_info():
    info = {"device": device, "model": MODEL_ID, "unet_dtype": str(getattr(getattr(pipe, "unet", None), "dtype", "?")),
            "steps": STEPS, "size": f"{WIDTH}x{HEIGHT}", "clip": ENABLE_CLIP, "pid": os.getpid()}
    if device == "cuda":
        info.update(gpu=torch.cuda.get_device_name(0), vram_total_gb=round(vram_gb, 1),
                    vram_reserved_gb=round(torch.cuda.memory_reserved(0) / 1e9, 1))
    return info


def heartbeat(db):
    db.execute("INSERT INTO worker_status (id, last_seen, info) VALUES (1, NOW(), %s) "
               "ON DUPLICATE KEY UPDATE last_seen = NOW(), info = VALUES(info)", (json.dumps(worker_info()),))


def ensure_single_worker(db, wait_seconds=20):
    """Hai worker cùng chạy sẽ giành GPU và tranh job. Nếu thấy worker khác còn 'thở' thì chờ nó tắt."""
    deadline = time.time() + wait_seconds
    while True:
        row = db.fetchone("SELECT TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age FROM worker_status WHERE id = 1")
        if not row or row["age"] is None or row["age"] >= 15:
            return
        if time.time() > deadline:
            sys.exit("LỖI: đã có một ai_server.py khác đang chạy. Hãy tắt nó trước (hoặc đợi ~15 giây nếu vừa tắt).")   # mã 1: giám sát sẽ thử lại
        log.warning("Phát hiện worker khác vừa hoạt động %ss trước — đợi thêm...", row["age"])
        time.sleep(3)


def recover_interrupted_jobs(db):
    """Worker tắt giữa chừng để lại job 'running' → xếp lại hàng (tối đa 2 lần thử), quá thì báo lỗi."""
    requeued, _ = db.execute("UPDATE jobs SET status='queued', stage='queued', step=0, total=0 "
                             "WHERE status='running' AND attempts < 2")
    failed, _ = db.execute("UPDATE jobs SET status='error', stage='error', finished_at=NOW(), "
                           "error_message='Máy chủ AI bị khởi động lại giữa chừng, vui lòng tạo lại.' "
                           "WHERE status='running'")
    if requeued or failed:
        log.warning("Khôi phục job dở dang: xếp lại %d, báo lỗi %d.", requeued, failed)


def claim_next_job(db):
    """Lấy job 'queued' cũ nhất và đánh dấu 'running' (UPDATE có điều kiện → không bao giờ nhận trùng/ nhận job vừa bị hủy)."""
    row = db.fetchone("SELECT id FROM jobs WHERE status = 'queued' ORDER BY id LIMIT 1")
    if not row:
        return None
    n, _ = db.execute("UPDATE jobs SET status='running', stage='reading', step=0, total=0, started_at=NOW(), "
                      "attempts=attempts+1 WHERE id = %s AND status = 'queued'", (row["id"],))
    if n != 1:
        return None
    return db.fetchone("SELECT id, user_id, poem, seed, style FROM jobs WHERE id = %s", (row["id"],))


def fail_job(db, job_id, message, mod_flag=None):
    db.execute("UPDATE jobs SET status='error', stage='error', error_message=%s, mod_flag=%s, finished_at=NOW() WHERE id = %s",
               (message[:250], mod_flag, job_id))


def process_job(db, job, clip_scorer=None):
    jid = job["id"]

    def on_stage(stage, step=0, total=0):
        db.execute("UPDATE jobs SET stage=%s, step=%s, total=%s WHERE id = %s AND status = 'running'",
                   (stage, step, total, jid))

    log.info("▶ Job #%d (user %d)", jid, job["user_id"])
    try:
        out = generate_image(job["poem"], job["seed"], on_stage, style=job.get("style"))
        filename = f"poem_{uuid.uuid4().hex[:10]}.png"
        out["image"].save(OUTPUT_DIR / filename, format="PNG")
        info = out["info"]
        _, image_id = db.execute(
            "INSERT INTO images (user_id, prompt, image_url, genre, seed, final_prompt, negative_prompt, interpretation, gen_seconds) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)",
            (job["user_id"], job["poem"], "outputs/" + filename, info["genre"], out["seed"],
             out["positive"], out["negative"], info["interpretation"], out["seconds"]))
        db.execute("UPDATE jobs SET status='done', stage='done', image_id=%s, finished_at=NOW() WHERE id = %s", (image_id, jid))
        log.info("✔ Job #%d xong: %s | tổng %.1fs | chi tiết %s | seed=%d", jid, filename, out["seconds"], out["timings"], out["seed"])
    except ModerationBlock as e:
        log.warning("⛔ Job #%d bị chặn [%s/%s] user %d", jid, e.source, e.category, job["user_id"])
        fail_job(db, jid, str(e), mod_flag=e.category)
        record_block(db, job["user_id"], jid, e.source, e.category, job["poem"])
        return
    except JobError as e:
        log.warning("✖ Job #%d: %s", jid, e)
        fail_job(db, jid, str(e))
        return
    except Exception as e:  # noqa: BLE001 — lỗi bất ngờ: ghi nhận cho job, worker vẫn sống để làm job kế tiếp
        log.exception("✖ Job #%d lỗi", jid)
        fail_job(db, jid, f"Lỗi sinh ảnh: {e}")
        return

    # Chấm điểm CLIP SAU khi đã báo xong, để người dùng thấy ảnh ngay; lỗi ở đây không ảnh hưởng ảnh.
    if clip_scorer:
        try:
            sc = clip_scorer.score(out["image"].convert("RGB"), job["poem"], out["positive"])
            db.execute("UPDATE images SET clip_poem=%s, clip_prompt=%s WHERE id = %s", (sc["clip_poem"], sc["clip_prompt"], image_id))
            log.info("   CLIP: thơ=%s prompt=%s", sc["clip_poem"], sc["clip_prompt"])
        except Exception as e:  # noqa: BLE001
            log.warning("   Không chấm được CLIP: %s", e)


def _heartbeat_loop(stop):
    """Luồng riêng báo 'còn sống' đều đặn — kể cả khi worker đang bận vẽ một ảnh mất vài phút,
    nếu không trang web sẽ tưởng AI server đã tắt."""
    from jobdb import Db
    hb_db = Db()
    while not stop.wait(HEARTBEAT_SECONDS):
        try:
            heartbeat(hb_db)
        except Exception as e:  # noqa: BLE001
            log.warning("Không ghi được nhịp tim: %s", e)
    hb_db.close()


def run_worker(db=None, stop=None, clip_scorer=None):
    """Vòng lặp chính. stop: threading.Event để dừng êm (dùng khi kiểm thử); mặc định chạy mãi tới khi Ctrl+C."""
    from jobdb import Db
    db = db or Db()
    stop = stop or threading.Event()
    check_schema(db)
    ensure_single_worker(db)
    recover_interrupted_jobs(db)
    heartbeat(db)
    beat = threading.Thread(target=_heartbeat_loop, args=(stop,), daemon=True)
    beat.start()
    log.info("Worker sẵn sàng — đang chờ việc trong hàng đợi (Ctrl+C để dừng).")
    try:
        while not stop.is_set():
            try:
                job = claim_next_job(db)
            except Exception as e:  # noqa: BLE001 — mất kết nối CSDL tạm thời: đợi rồi thử lại
                log.warning("Lỗi đọc hàng đợi: %s", e)
                stop.wait(3)
                continue
            if job is None:
                stop.wait(POLL_SECONDS)
                continue
            process_job(db, job, clip_scorer)
    finally:
        stop.set()            # dừng luồng nhịp tim (nếu thoát do lỗi) rồi mới đánh dấu "đã tắt"
        beat.join(timeout=HEARTBEAT_SECONDS + 2)
        try:   # báo "đã tắt" ngay, để trang web hiện đúng và worker mới khởi động không phải chờ
            db.execute("UPDATE worker_status SET last_seen = NOW() - INTERVAL 1 DAY WHERE id = 1")
        except Exception:  # noqa: BLE001
            pass


def main():
    """Điểm vào của chương trình. Ctrl+C và tín hiệu tắt (SIGTERM) được xử lý như nhau: dừng êm và đánh dấu 'đã tắt'."""
    import signal

    def _stop(*_):
        raise KeyboardInterrupt
    for name in ("SIGTERM", "SIGBREAK"):     # SIGBREAK: Windows, trình giám sát gửi CTRL_BREAK để dừng êm
        sig = getattr(signal, name, None)
        if sig is None:
            continue
        try:
            signal.signal(sig, _stop)
        except (ValueError, OSError):
            pass    # không đặt được (ví dụ không phải luồng chính) thì bỏ qua

    scorer = None
    if ENABLE_CLIP:
        from clip_eval import ClipScorer
        scorer = ClipScorer()      # model nạp lần đầu khi chấm điểm ảnh đầu tiên (chạy CPU)
        log.info("ENABLE_CLIP=1: sẽ chấm điểm CLIP sau mỗi ảnh (lần đầu tải model ~1GB).")
    try:
        run_worker(clip_scorer=scorer)
    except KeyboardInterrupt:
        log.info("Đã dừng worker.")


if __name__ == "__main__":
    main()

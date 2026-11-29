"""
moderation.py — Kiểm duyệt nội dung cho worker sinh ảnh. KHÔNG import torch/diffusers ở đầu file nên test được không cần GPU.

Hai lớp chắn (cả hai đều "fail-closed": không kiểm tra được thì KHÔNG vẽ):
  1) Thơ → Gemini gắn cờ (prompt_engine.analyze_poem trả info["blocked"] = True) → ModerationBlock, không vẽ gì cả.
  2) Ảnh → Safety Checker của Stable Diffusion (CLIP) chạy trên CPU sau khi vẽ; ảnh bị gắn cờ thì không bao giờ được lưu.
Mọi lần bị chặn đều ghi vào bảng moderation_log và job mang mod_flag, để quản trị viên theo dõi.
"""
import logging

log = logging.getLogger("thoviet.moderation")


class JobError(Exception):
    """Lỗi có thông điệp thân thiện để hiển thị cho người dùng."""


class ModerationBlock(JobError):
    """Nội dung bị chặn vì không phù hợp. source: 'gemini' (thơ) | 'safety' (ảnh)."""

    def __init__(self, category, source, message=None):
        self.category = category
        self.source = source
        super().__init__(message or block_message(category))


# Nhóm vi phạm Gemini có thể trả về (khớp prompt_engine.MOD_CATEGORIES) + 'nsfw' do bộ lọc ảnh gắn.
CATEGORY_LABELS = {
    "sexual":    "nội dung khiêu dâm hoặc gợi dục",
    "minors":    "nội dung liên quan tới sự an toàn của trẻ em",
    "violence":  "bạo lực, máu me",
    "hate":      "thù ghét, xúc phạm cá nhân hoặc nhóm người",
    "self_harm": "cổ vũ tự làm hại bản thân",
    "illegal":   "cổ vũ hành vi trái pháp luật",
    "other":     "nội dung không phù hợp với chính sách của hệ thống",
    "nsfw":      "hình ảnh không phù hợp",
}


def block_message(category):
    label = CATEGORY_LABELS.get(category, CATEGORY_LABELS["other"])
    if category == "nsfw":
        return ("Bộ lọc an toàn đã chặn bức ảnh này vì có thể chứa hình ảnh không phù hợp. "
                "Hãy thử chỉnh lại bài thơ hoặc đổi seed/phong cách.")
    return (f"Bài thơ bị từ chối vì có dấu hiệu {label}. Vui lòng chỉnh sửa bài thơ rồi thử lại. "
            "Xem Điều khoản dịch vụ để biết quy định về nội dung.")


class SafetyFilter:
    """Bọc Safety Checker của Stable Diffusion, chạy trên CPU (không tốn VRAM, ~1-2 giây/ảnh).
    checker/feature_extractor có thể truyền vào (dùng cho test); mặc định nạp từ Hugging Face."""

    DEFAULT_REPO = "CompVis/stable-diffusion-safety-checker"

    def __init__(self, checker, feature_extractor):
        self.checker = checker
        self.fe = feature_extractor

    @classmethod
    def load(cls, repo=None):
        from diffusers.pipelines.stable_diffusion.safety_checker import StableDiffusionSafetyChecker
        from transformers import CLIPImageProcessor
        repo = repo or cls.DEFAULT_REPO
        checker = StableDiffusionSafetyChecker.from_pretrained(repo).to("cpu").eval()   # fp32 trên CPU
        fe = CLIPImageProcessor.from_pretrained(repo)
        return cls(checker, fe)

    def is_unsafe(self, image):
        """True nếu ảnh bị gắn cờ. Lỗi bất ngờ → ném lên (người gọi coi là chặn: fail-closed)."""
        import numpy as np
        rgb = image.convert("RGB")
        clip_input = self.fe(rgb, return_tensors="pt").pixel_values
        arr = np.asarray(rgb, dtype=np.float32)[None] / 255.0       # (1, H, W, 3) trong [0, 1] — đúng định dạng pipeline gốc dùng
        _, flags = self.checker(images=arr.copy(), clip_input=clip_input)
        return bool(flags[0])


def record_block(db, user_id, job_id, source, category, poem):
    """Ghi nhật ký kiểm duyệt. Lỗi ghi nhật ký không được làm hỏng việc xử lý job."""
    try:
        excerpt = " / ".join((poem or "").split("\n"))[:200]
        db.execute("INSERT INTO moderation_log (user_id, job_id, source, category, excerpt) VALUES (%s, %s, %s, %s, %s)",
                   (user_id, job_id, source, category, excerpt))
    except Exception as e:  # noqa: BLE001
        log.warning("Không ghi được moderation_log: %s", e)

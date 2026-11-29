"""
clip_eval.py — Đo độ khớp giữa ảnh sinh ra và bài thơ bằng CLIP.

Hai điểm cho mỗi ảnh (đều là độ tương đồng cosine, nằm trong [-1, 1]):
  clip_poem   : ảnh  ↔  bài thơ TIẾNG VIỆT   (bộ mã hóa văn bản CLIP đa ngôn ngữ, hỗ trợ tiếng Việt)
  clip_prompt : ảnh  ↔  prompt TIẾNG ANH đã gửi cho Stable Diffusion (CLIP gốc)

⚠ Cách đọc điểm: CLIP ViT-B/32 thường cho 0.15–0.35 với cặp ảnh–văn bản "khớp"; con số tuyệt đối KHÔNG có ý nghĩa
  riêng. Chỉ nên dùng để SO SÁNH TƯƠNG ĐỐI giữa các cấu hình trên CÙNG một bộ thơ (ví dụ trước/sau khi cải tiến),
  lấy trung bình trên nhiều bài, và nên đối chiếu với đánh giá 👍/👎 của người dùng.

Cách dùng:
  python clip_eval.py db                       chấm các ảnh trong CSDL chưa có điểm (thêm --all để chấm lại tất cả)
  python clip_eval.py folder --manifest m.csv  chấm một thư mục ảnh (m.csv: cột poem,file[,label][,prompt])
                                               → in trung bình theo label; thêm --out ketqua.csv để lưu chi tiết

Cần:  pip install sentence-transformers   (lần đầu tải 2 model CLIP ~1 GB, chạy trên CPU nên không tranh VRAM với Stable Diffusion)
"""
import argparse
import csv
import math
import statistics
import sys
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent
OUTPUT_DIR = BASE_DIR / "outputs"

IMG_MODEL_NAME = "clip-ViT-B-32"                                        # ảnh + văn bản tiếng Anh
TXT_MULTI_NAME = "sentence-transformers/clip-ViT-B-32-multilingual-v1"  # văn bản đa ngôn ngữ (có tiếng Việt), cùng không gian với trên


def cosine(a, b):
    """Độ tương đồng cosine của hai vector (list hoặc numpy). Trả về 0.0 nếu một vector bằng 0."""
    dot = sum(float(x) * float(y) for x, y in zip(a, b))
    na = math.sqrt(sum(float(x) * float(x) for x in a))
    nb = math.sqrt(sum(float(y) * float(y) for y in b))
    return 0.0 if na == 0 or nb == 0 else dot / (na * nb)


class ClipScorer:
    """Bọc hai model CLIP. Có thể truyền model giả (có hàm .encode) khi kiểm thử; mặc định tải model thật khi cần."""

    def __init__(self, img_model=None, txt_model=None, device="cpu"):
        self._img, self._txt, self.device = img_model, txt_model, device

    def _load(self):
        if self._img is None or self._txt is None:
            from sentence_transformers import SentenceTransformer   # import muộn: không bắt buộc khi không dùng CLIP
            self._img = self._img or SentenceTransformer(IMG_MODEL_NAME, device=self.device)
            self._txt = self._txt or SentenceTransformer(TXT_MULTI_NAME, device=self.device)

    def score(self, image, poem, prompt=None):
        """image: PIL.Image. Trả về {'clip_poem': float|None, 'clip_prompt': float|None}."""
        self._load()
        img_vec = self._img.encode(image)
        out = {"clip_poem": None, "clip_prompt": None}
        if poem and poem.strip():
            out["clip_poem"] = round(cosine(img_vec, self._txt.encode(poem.strip())), 4)
        if prompt and prompt.strip():
            out["clip_prompt"] = round(cosine(img_vec, self._img.encode(prompt.strip())), 4)   # CLIP tự cắt ở 77 token
        return out


def summarize(rows, key="clip_poem"):
    """rows: list dict có 'label' và điểm → {label: (n, trung bình, độ lệch chuẩn)}. Bỏ qua dòng không có điểm."""
    groups = {}
    for r in rows:
        v = r.get(key)
        if v in (None, ""):
            continue
        groups.setdefault(r.get("label") or "(không nhãn)", []).append(float(v))
    return {k: (len(v), statistics.fmean(v), statistics.pstdev(v) if len(v) > 1 else 0.0) for k, v in groups.items()}


def image_path_from_url(image_url):
    """image_url có thể là 'outputs/x.png' (mới) hoặc '/thoviet/outputs/x.png' (cũ) → luôn trỏ vào thư mục outputs."""
    return OUTPUT_DIR / Path(str(image_url)).name


def score_database(scorer, db, rescore_all=False, limit=None, log=print):
    """Chấm các ảnh trong bảng images; trả về (số ảnh đã chấm, số ảnh bị bỏ qua vì thiếu file/lỗi)."""
    from PIL import Image
    where = "" if rescore_all else "WHERE clip_poem IS NULL"
    sql = f"SELECT id, prompt, image_url, final_prompt FROM images {where} ORDER BY id" + (f" LIMIT {int(limit)}" if limit else "")
    done = skipped = 0
    for row in db.fetchall(sql):
        path = image_path_from_url(row["image_url"])
        if not path.exists():
            log(f"  bỏ qua #{row['id']}: không thấy file {path.name}")
            skipped += 1
            continue
        try:
            with Image.open(path) as im:
                sc = scorer.score(im.convert("RGB"), row["prompt"], row.get("final_prompt"))
        except Exception as e:  # noqa: BLE001
            log(f"  bỏ qua #{row['id']}: {e}")
            skipped += 1
            continue
        db.execute("UPDATE images SET clip_poem = %s, clip_prompt = %s WHERE id = %s", (sc["clip_poem"], sc["clip_prompt"], row["id"]))
        done += 1
    return done, skipped


def score_folder(scorer, manifest_path, log=print):
    """Chấm các ảnh liệt kê trong manifest CSV (cột: poem, file; tùy chọn: label, prompt). Trả về list dict kết quả."""
    from PIL import Image
    manifest_path = Path(manifest_path)
    rows = []
    with open(manifest_path, encoding="utf-8-sig", newline="") as f:
        for r in csv.DictReader(f):
            path = manifest_path.parent / r["file"]
            if not path.exists():
                log(f"  bỏ qua: không thấy file {r['file']}")
                continue
            with Image.open(path) as im:
                sc = scorer.score(im.convert("RGB"), r.get("poem", ""), r.get("prompt"))
            rows.append({"label": r.get("label", ""), "file": r["file"], "poem": r.get("poem", ""), **sc})
    return rows


def print_summary(rows, log=print):
    for key, title in (("clip_poem", "Ảnh ↔ thơ tiếng Việt"), ("clip_prompt", "Ảnh ↔ prompt tiếng Anh")):
        s = summarize(rows, key)
        if not s:
            continue
        log(f"\n{title}  (cosine, càng cao càng khớp)")
        for label, (n, mean, sd) in sorted(s.items()):
            log(f"  {label:<24} n={n:<4} trung bình={mean:.4f}  độ lệch chuẩn={sd:.4f}")


def main(argv=None):
    ap = argparse.ArgumentParser(description="Đo độ khớp thơ–ảnh bằng CLIP")
    sub = ap.add_subparsers(dest="cmd", required=True)
    p_db = sub.add_parser("db", help="chấm ảnh trong CSDL")
    p_db.add_argument("--all", action="store_true", help="chấm lại cả ảnh đã có điểm")
    p_db.add_argument("--limit", type=int, default=None)
    p_f = sub.add_parser("folder", help="chấm một thư mục ảnh theo manifest CSV")
    p_f.add_argument("--manifest", required=True)
    p_f.add_argument("--out", default=None, help="lưu kết quả chi tiết ra CSV")
    args = ap.parse_args(argv)

    try:
        from dotenv import load_dotenv
        load_dotenv(BASE_DIR / ".env")
    except ImportError:
        pass

    scorer = ClipScorer()
    if args.cmd == "db":
        from jobdb import Db
        db = Db()
        done, skipped = score_database(scorer, db, rescore_all=args.all, limit=args.limit)
        print(f"Đã chấm {done} ảnh, bỏ qua {skipped}.")
        rows = db.fetchall("SELECT 'CSDL' AS label, clip_poem, clip_prompt FROM images WHERE clip_poem IS NOT NULL")
        print_summary(rows)
    else:
        rows = score_folder(scorer, args.manifest)
        print_summary(rows)
        if args.out:
            with open(args.out, "w", encoding="utf-8-sig", newline="") as f:
                w = csv.DictWriter(f, fieldnames=["label", "file", "poem", "clip_poem", "clip_prompt"])
                w.writeheader()
                w.writerows(rows)
            print(f"\nĐã lưu chi tiết: {args.out}")


if __name__ == "__main__":
    sys.exit(main())

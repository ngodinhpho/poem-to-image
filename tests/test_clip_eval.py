"""Test phần toán/thống kê/đọc ghi của clip_eval.py bằng model GIẢ (không cần tải CLIP thật, không cần CSDL).
Chạy:  python -m unittest discover -s tests -v"""
import csv
import os
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import clip_eval as ce  # noqa: E402

try:
    from PIL import Image
except ImportError:  # pragma: no cover
    Image = None


class FakeEnc:
    """Ảnh → [1,0]; văn bản chứa 'prompt' → [0.6,0.8]; văn bản khác → [0,1]."""
    def __init__(self):
        self.calls = 0

    def encode(self, x):
        self.calls += 1
        if Image is not None and isinstance(x, Image.Image):
            return [1.0, 0.0]
        return [0.6, 0.8] if "prompt" in str(x) else [0.0, 1.0]


class CosineTests(unittest.TestCase):
    def test_basic_values(self):
        self.assertAlmostEqual(ce.cosine([1, 2, 3], [1, 2, 3]), 1.0)
        self.assertAlmostEqual(ce.cosine([1, 0], [0, 1]), 0.0)
        self.assertAlmostEqual(ce.cosine([1, 0], [-1, 0]), -1.0)
        self.assertAlmostEqual(ce.cosine([2, 0], [5, 0]), 1.0)          # không phụ thuộc độ dài vector

    def test_zero_vector_is_safe(self):
        self.assertEqual(ce.cosine([0, 0], [1, 1]), 0.0)


class SummarizeTests(unittest.TestCase):
    def test_groups_mean_and_std(self):
        rows = [{"label": "moi", "clip_poem": 0.30}, {"label": "moi", "clip_poem": 0.20},
                {"label": "cu", "clip_poem": 0.10}, {"label": "cu", "clip_poem": None}, {"label": "cu", "clip_poem": ""}]
        s = ce.summarize(rows)
        self.assertEqual(s["moi"][0], 2)
        self.assertAlmostEqual(s["moi"][1], 0.25)
        self.assertAlmostEqual(s["moi"][2], 0.05)                        # độ lệch chuẩn tổng thể của {0.2, 0.3}
        self.assertEqual(s["cu"][0], 1)                                   # dòng không có điểm bị bỏ qua
        self.assertEqual(s["cu"][2], 0.0)                                 # 1 mẫu → độ lệch 0

    def test_missing_label_and_other_key(self):
        s = ce.summarize([{"clip_prompt": 0.4}, {"label": "", "clip_prompt": 0.6}], key="clip_prompt")
        self.assertEqual(list(s), ["(không nhãn)"])
        self.assertAlmostEqual(s["(không nhãn)"][1], 0.5)


class ScorerTests(unittest.TestCase):
    @unittest.skipIf(Image is None, "cần Pillow")
    def test_scores_and_rounding(self):
        enc = FakeEnc()
        sc = ce.ClipScorer(enc, enc).score(Image.new("RGB", (8, 8)), "bài thơ", "prompt tiếng Anh")
        self.assertEqual(sc, {"clip_poem": 0.0, "clip_prompt": 0.6})

    @unittest.skipIf(Image is None, "cần Pillow")
    def test_empty_poem_or_prompt_gives_none(self):
        enc = FakeEnc()
        sc = ce.ClipScorer(enc, enc).score(Image.new("RGB", (8, 8)), "   ", None)
        self.assertEqual(sc, {"clip_poem": None, "clip_prompt": None})

    @unittest.skipIf(Image is None, "cần Pillow")
    def test_fake_models_do_not_trigger_real_download(self):
        # Truyền model giả thì KHÔNG được import sentence_transformers (máy thử không có)
        enc = FakeEnc()
        ce.ClipScorer(enc, enc).score(Image.new("RGB", (8, 8)), "thơ", "prompt")
        self.assertNotIn("sentence_transformers", sys.modules)


class PathTests(unittest.TestCase):
    def test_old_new_and_hostile_urls_stay_inside_outputs(self):
        for url in ("outputs/a.png", "/thoviet/outputs/a.png", "outputs/../a.png", "../../etc/a.png", r"C:\x\a.png".replace("\\", "/")):
            self.assertEqual(ce.image_path_from_url(url), ce.OUTPUT_DIR / "a.png", url)


@unittest.skipIf(Image is None, "cần Pillow")
class FolderTests(unittest.TestCase):
    def test_score_folder_reads_manifest_utf8_and_skips_missing(self):
        with tempfile.TemporaryDirectory() as d:
            d = Path(d)
            Image.new("RGB", (8, 8)).save(d / "001.png")
            Image.new("RGB", (8, 8)).save(d / "002.png")
            with open(d / "manifest.csv", "w", encoding="utf-8-sig", newline="") as f:     # giống file benchmark.py ghi (có BOM)
                w = csv.DictWriter(f, fieldnames=["label", "file", "poem", "prompt"])
                w.writeheader()
                w.writerow({"label": "moi", "file": "001.png", "poem": "Công cha như núi", "prompt": "prompt a"})
                w.writerow({"label": "cu", "file": "002.png", "poem": "Nghĩa mẹ", "prompt": ""})
                w.writerow({"label": "cu", "file": "khong_co.png", "poem": "x", "prompt": ""})
            enc = FakeEnc()
            logs = []
            rows = ce.score_folder(ce.ClipScorer(enc, enc), d / "manifest.csv", log=logs.append)
            self.assertEqual(len(rows), 2)
            self.assertTrue(any("khong_co.png" in m for m in logs))
            self.assertEqual(rows[0]["poem"], "Công cha như núi")                           # tiếng Việt + BOM đọc đúng
            self.assertEqual((rows[0]["label"], rows[0]["clip_prompt"]), ("moi", 0.6))
            self.assertIsNone(rows[1]["clip_prompt"])                                      # prompt rỗng → không chấm

    def test_print_summary_lists_each_label(self):
        out = []
        ce.print_summary([{"label": "moi", "clip_poem": 0.3, "clip_prompt": 0.4}, {"label": "cu", "clip_poem": 0.2, "clip_prompt": None}], log=out.append)
        text = "\n".join(out)
        self.assertIn("moi", text)
        self.assertIn("cu", text)
        self.assertIn("0.3000", text)


if __name__ == "__main__":
    unittest.main()

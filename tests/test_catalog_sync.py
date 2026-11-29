"""Giữ danh mục phong cách của giao diện (catalog.php) luôn khớp với STYLES của prompt_engine.py.
Nếu thêm/xóa một phong cách ở một bên mà quên bên kia, test này sẽ báo lỗi."""
import os
import re
import sys
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ROOT)
import prompt_engine as pe  # noqa: E402


def catalog_keys():
    php = open(os.path.join(ROOT, "catalog.php"), encoding="utf-8").read()
    block = php[php.index("const STYLE_CATALOG"):php.index("];")]
    return re.findall(r"'([a-z_]+)'\s*=>\s*\[", block)


class CatalogSyncTests(unittest.TestCase):
    def test_same_keys_same_order(self):
        self.assertEqual(catalog_keys(), list(pe.STYLES), "catalog.php và prompt_engine.STYLES phải cùng khóa, cùng thứ tự")

    def test_default_genre_exists(self):
        self.assertIn(pe.DEFAULT_GENRE, catalog_keys())

    def test_every_style_has_positive_and_negative_text(self):
        for key, (pos, neg) in pe.STYLES.items():
            self.assertTrue(pos.strip() and neg.strip(), key)

    def test_gallery_and_admin_use_shared_catalog(self):
        for f in ("gallery.php", "admin.php"):
            self.assertIn("genre_labels()", open(os.path.join(ROOT, f), encoding="utf-8").read(), f)

    def test_sample_poems_are_short_and_two_lines(self):
        php = open(os.path.join(ROOT, "catalog.php"), encoding="utf-8").read()
        poems = re.findall(r'"([^"]*\\n[^"]*)"\]', php[php.index("function sample_poems"):])
        self.assertEqual(len(poems), 6)
        for p in poems:
            self.assertLess(len(p), 200)


if __name__ == "__main__":
    unittest.main()

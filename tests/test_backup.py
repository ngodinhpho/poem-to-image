"""Test phần không cần MySQL của backup_db.py: dọn bản cũ, tuổi bản mới nhất, file tùy chọn tạm."""
import os
import sys
import tempfile
import time
import unittest
from pathlib import Path

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import backup_db as bk  # noqa: E402


def touch(d, name, age_hours):
    p = Path(d) / name
    p.write_bytes(b"x")
    t = time.time() - age_hours * 3600
    os.utime(p, (t, t))
    return p


class PruneTests(unittest.TestCase):
    def test_keeps_newest_n_of_each_kind_and_never_touches_prerestore(self):
        with tempfile.TemporaryDirectory() as d:
            for i in range(5):
                touch(d, f"thoviet_2026010{i}_000000.sql.gz", age_hours=100 - i)    # i lớn = mới hơn
            touch(d, "prerestore_20260101_000000.sql.gz", age_hours=500)
            touch(d, "thoviet_images_20260101_000000.zip", age_hours=300)
            removed = bk.prune(Path(d), keep=2)
            left = sorted(p.name for p in Path(d).iterdir())
            self.assertEqual(len(removed), 3)
            self.assertIn("thoviet_20260104_000000.sql.gz", left)
            self.assertIn("thoviet_20260103_000000.sql.gz", left)
            self.assertNotIn("thoviet_20260100_000000.sql.gz", left)
            self.assertIn("prerestore_20260101_000000.sql.gz", left)
            self.assertIn("thoviet_images_20260101_000000.zip", left)

    def test_keep_never_drops_below_one(self):
        with tempfile.TemporaryDirectory() as d:
            touch(d, "thoviet_a.sql.gz", 2)
            touch(d, "thoviet_b.sql.gz", 1)
            bk.prune(Path(d), keep=0)
            self.assertEqual([p.name for p in Path(d).iterdir()], ["thoviet_b.sql.gz"])


class AgeTests(unittest.TestCase):
    def test_none_when_no_backup(self):
        with tempfile.TemporaryDirectory() as d:
            self.assertIsNone(bk.latest_backup_age_hours(Path(d)))

    def test_age_of_newest_in_hours(self):
        with tempfile.TemporaryDirectory() as d:
            touch(d, "thoviet_old.sql.gz", 50)
            touch(d, "thoviet_new.sql.gz", 3)
            touch(d, "prerestore_x.sql.gz", 0)           # bản prerestore không tính
            self.assertAlmostEqual(bk.latest_backup_age_hours(Path(d)), 3, delta=0.1)


class DefaultsFileTests(unittest.TestCase):
    def test_password_with_quotes_and_backslash_is_escaped_and_file_is_private(self):
        old = {k: os.environ.get(k) for k in ("DB_USER", "DB_PASS", "DB_SOCKET", "DB_HOST", "DB_PORT")}
        os.environ.update(DB_USER="u", DB_PASS='p"a\\ss', DB_HOST="h", DB_PORT="3307")
        os.environ.pop("DB_SOCKET", None)
        path = bk.write_defaults_file()
        try:
            text = Path(path).read_text(encoding="utf-8")
            self.assertIn('password="p\\"a\\\\ss"', text)
            self.assertIn("port=3307", text)
            self.assertNotIn("socket", text)
            if os.name != "nt":
                self.assertEqual(os.stat(path).st_mode & 0o077, 0)      # chỉ chủ sở hữu đọc được
        finally:
            os.unlink(path)
            for k, v in old.items():
                if v is None:
                    os.environ.pop(k, None)
                else:
                    os.environ[k] = v


if __name__ == "__main__":
    unittest.main()

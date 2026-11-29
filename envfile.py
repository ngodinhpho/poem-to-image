"""Đọc file .env dùng chung cho các script phụ (backup_db.py, start_ai_server.py). Dùng python-dotenv nếu có, không thì tự đọc."""
import os
from pathlib import Path


def load_env(base_dir):
    path = Path(base_dir) / ".env"
    try:
        from dotenv import load_dotenv
        load_dotenv(path)
        return
    except ImportError:
        pass
    if not path.is_file():
        return
    for line in path.read_text(encoding="utf-8-sig").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, val = line.split("=", 1)
        val = val.strip()
        if len(val) >= 2 and val[0] in "\"'" and val[-1] == val[0]:
            val = val[1:-1]
        os.environ.setdefault(key.strip(), val)


def env_int(name, default):
    try:
        return int(os.environ.get(name, default))
    except ValueError:
        return default

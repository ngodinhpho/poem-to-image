"""Kết nối MySQL/MariaDB cho worker (dùng chung ai_server.py và clip_eval.py). Đọc cùng biến .env với PHP."""
import os

import pymysql


class Db:
    """Bọc pymysql: tự nối lại khi kết nối bị ngắt (MySQL đóng kết nối nhàn rỗi sau wait_timeout)."""

    def __init__(self):
        self.conn = None
        self._connect()

    def _connect(self):
        self.conn = pymysql.connect(
            host=os.environ.get("DB_HOST", "localhost"),
            port=int(os.environ.get("DB_PORT", "3306")),
            user=os.environ.get("DB_USER", "root"),
            password=os.environ.get("DB_PASS", ""),
            database=os.environ.get("DB_NAME", "thoviet_db"),
            unix_socket=os.environ.get("DB_SOCKET") or None,   # chỉ cần khi MySQL chỉ mở socket (Linux/macOS)
            charset="utf8mb4", autocommit=True, connect_timeout=5,
            cursorclass=pymysql.cursors.DictCursor,
        )

    def _cursor(self):
        self.conn.ping(reconnect=True)
        return self.conn.cursor()

    def fetchone(self, sql, params=()):
        with self._cursor() as cur:
            cur.execute(sql, params)
            return cur.fetchone()

    def fetchall(self, sql, params=()):
        with self._cursor() as cur:
            cur.execute(sql, params)
            return cur.fetchall()

    def execute(self, sql, params=()):
        """Trả về (số dòng bị ảnh hưởng, id vừa chèn)."""
        with self._cursor() as cur:
            cur.execute(sql, params)
            return cur.rowcount, cur.lastrowid

    def close(self):
        try:
            self.conn.close()
        except Exception:  # noqa: BLE001
            pass

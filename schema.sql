-- THOVIET — lược đồ CSDL (MariaDB của XAMPP).
-- Import: phpMyAdmin → tab "Import" → chọn file này.  Hoặc:  mysql -u root < schema.sql
--
-- Dùng được cho CẢ HAI trường hợp:
--   * CSDL mới: tạo bảng đầy đủ.
--   * CSDL cũ (đã có users/images từ bản trước): chỉ thêm các cột mới, dữ liệu cũ giữ nguyên.
-- Lưu ý: "ADD COLUMN IF NOT EXISTS" chạy trên MariaDB (XAMPP). MySQL 8 không hỗ trợ cú pháp này.

CREATE DATABASE IF NOT EXISTS thoviet_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE thoviet_db;

CREATE TABLE IF NOT EXISTS users (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(50)  NOT NULL UNIQUE,
    email      VARCHAR(100) NOT NULL UNIQUE,
    password   VARCHAR(255) NOT NULL,          -- password_hash() của PHP
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS images (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT          NOT NULL,
    prompt     TEXT         NOT NULL,          -- bài thơ người dùng nhập
    image_url  VARCHAR(255) NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_images_user_time (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Các cột mới: lưu đủ thông tin để tái hiện/so sánh/đánh giá kết quả (phục vụ phần thực nghiệm niên luận).
ALTER TABLE images ADD COLUMN IF NOT EXISTS genre           VARCHAR(32)  NULL AFTER image_url;
ALTER TABLE images ADD COLUMN IF NOT EXISTS seed            BIGINT       NULL AFTER genre;
ALTER TABLE images ADD COLUMN IF NOT EXISTS final_prompt    TEXT         NULL AFTER seed;
ALTER TABLE images ADD COLUMN IF NOT EXISTS negative_prompt TEXT         NULL AFTER final_prompt;
ALTER TABLE images ADD COLUMN IF NOT EXISTS interpretation  TEXT         NULL AFTER negative_prompt;
ALTER TABLE images ADD COLUMN IF NOT EXISTS gen_seconds     FLOAT        NULL AFTER interpretation;

-- Ảnh yêu thích và đánh giá của người dùng (rating: 1 = 👍, -1 = 👎, NULL = chưa đánh giá).
ALTER TABLE images ADD COLUMN IF NOT EXISTS is_favorite TINYINT(1) NOT NULL DEFAULT 0 AFTER gen_seconds;
ALTER TABLE images ADD COLUMN IF NOT EXISTS rating      TINYINT      NULL AFTER is_favorite;
CREATE INDEX IF NOT EXISTS idx_images_fav ON images (user_id, is_favorite, created_at);

-- "Ghi nhớ đăng nhập": CSDL chỉ lưu SHA-256 của mã bí mật trong cookie, không lưu chính mã đó.
-- (Cố ý không dùng FOREIGN KEY để import không lỗi nếu kiểu cột users.id của bạn khác INT; token mồ côi vô hại vì luôn JOIN với users.)
CREATE TABLE IF NOT EXISTS remember_tokens (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT         NOT NULL,
    selector       CHAR(18)    NOT NULL UNIQUE,
    validator_hash CHAR(64)    NOT NULL,
    expires_at     DATETIME    NOT NULL,
    created_at     TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_remember_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ═══════════════════════════════════════════════════════════════════
--  HÀNG ĐỢI TẠO ẢNH (bất đồng bộ), TRẠNG THÁI WORKER, QUẢN TRỊ, ĐIỂM CLIP, CHỐNG DÒ MẬT KHẨU
-- ═══════════════════════════════════════════════════════════════════

-- Mỗi lần bấm "Tạo ảnh" = 1 dòng ở đây. Máy chủ web chỉ xếp hàng; worker Python (ai_server.py) lấy ra làm.
--   queued → running → done | error          (stage: giai đoạn chi tiết để hiện thanh tiến trình)
CREATE TABLE IF NOT EXISTS jobs (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT          NOT NULL,
    poem          TEXT         NOT NULL,
    seed          BIGINT       NULL,                              -- NULL = để worker chọn ngẫu nhiên
    status        ENUM('queued','running','done','error') NOT NULL DEFAULT 'queued',
    stage         VARCHAR(16)  NOT NULL DEFAULT 'queued',         -- queued|reading|drawing|faces|finishing|done|error
    step          SMALLINT     NOT NULL DEFAULT 0,
    total         SMALLINT     NOT NULL DEFAULT 0,
    attempts      TINYINT      NOT NULL DEFAULT 0,
    image_id      INT          NULL,
    error_message VARCHAR(255) NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at    DATETIME     NULL,
    finished_at   DATETIME     NULL,
    INDEX idx_jobs_status (status, id),
    INDEX idx_jobs_user   (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Worker báo "tôi còn sống" mỗi vài giây (1 dòng duy nhất, id = 1).
CREATE TABLE IF NOT EXISTS worker_status (
    id        TINYINT  NOT NULL PRIMARY KEY,
    last_seen DATETIME NOT NULL,
    info      TEXT     NULL                                       -- JSON: thiết bị, model, dtype, VRAM...
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Quản trị viên: sau khi đăng ký, tự gán bằng lệnh:  UPDATE users SET is_admin = 1 WHERE username = 'ten_cua_ban';
ALTER TABLE users ADD COLUMN IF NOT EXISTS is_admin TINYINT(1) NOT NULL DEFAULT 0;

-- Điểm CLIP đo độ khớp ảnh–thơ (cosine, càng cao càng khớp; chỉ có giá trị khi chạy clip_eval.py hoặc bật ENABLE_CLIP=1).
ALTER TABLE images ADD COLUMN IF NOT EXISTS clip_poem   FLOAT NULL;   -- ảnh ↔ bài thơ tiếng Việt (CLIP đa ngôn ngữ)
ALTER TABLE images ADD COLUMN IF NOT EXISTS clip_prompt FLOAT NULL;   -- ảnh ↔ prompt tiếng Anh đã gửi cho Stable Diffusion

-- Ghi lại các lần đăng nhập/đăng ký (thành công hoặc thất bại) để chặn dò mật khẩu.
CREATE TABLE IF NOT EXISTS login_attempts (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    kind       VARCHAR(10)  NOT NULL,                             -- 'login' | 'register'
    ip         VARCHAR(45)  NOT NULL,
    username   VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_la_ip   (kind, ip, created_at),
    INDEX idx_la_user (kind, username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ═══════════════════════════════════════════════════════════════════
--  PHONG CÁCH NGƯỜI DÙNG CHỌN, CHIA SẺ ẢNH
-- ═══════════════════════════════════════════════════════════════════

-- Phong cách người dùng ép (NULL = để AI tự chọn theo bài thơ). Giá trị trùng khóa STYLES trong prompt_engine.py.
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS style VARCHAR(32) NULL AFTER seed;

-- Chia sẻ ảnh: share_token = liên kết công khai (NULL = không chia sẻ); is_public = hiện trong trang Cộng đồng.
ALTER TABLE images ADD COLUMN IF NOT EXISTS share_token CHAR(32) NULL;
ALTER TABLE images ADD COLUMN IF NOT EXISTS is_public   TINYINT(1) NOT NULL DEFAULT 0;
CREATE UNIQUE INDEX IF NOT EXISTS uq_images_share  ON images (share_token);
CREATE INDEX        IF NOT EXISTS idx_images_public ON images (is_public, created_at);

-- Ngày tham gia (hiện ở trang Tài khoản). Người dùng cũ sẽ nhận ngày chạy lệnh này.
ALTER TABLE users ADD COLUMN IF NOT EXISTS created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;

-- ═══════════════════════════════════════════════════════════════════
--  CỘNG ĐỒNG: LIKE / DISLIKE / BÁO CÁO VI PHẠM
-- ═══════════════════════════════════════════════════════════════════

-- Bình chọn của người xem trong trang Cộng đồng (KHÔNG liên quan tới cột images.rating là tự chấm ảnh của chủ sở hữu).
-- Mỗi người chỉ có 1 phiếu cho mỗi ảnh (khóa chính), value: 1 = thích, -1 = không thích.
CREATE TABLE IF NOT EXISTS image_votes (
    image_id   INT        NOT NULL,
    user_id    INT        NOT NULL,
    value      TINYINT    NOT NULL,
    created_at TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (image_id, user_id),
    INDEX idx_votes_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Báo cáo ảnh vi phạm chính sách. Mỗi người chỉ báo cáo một ảnh một lần.
--   status: open = chờ quản trị viên xem; upheld = đã xác nhận vi phạm; dismissed = bỏ qua (báo nhầm)
CREATE TABLE IF NOT EXISTS image_reports (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    image_id    INT          NOT NULL,
    reporter_id INT          NOT NULL,
    reason      VARCHAR(20)  NOT NULL,
    note        VARCHAR(300) NULL,
    status      ENUM('open','upheld','dismissed') NOT NULL DEFAULT 'open',
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at  DATETIME     NULL,
    UNIQUE KEY uq_report_once (image_id, reporter_id),
    INDEX idx_reports_status (status, image_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ảnh bị gỡ khỏi Cộng đồng/liên kết chia sẻ (do đủ số báo cáo hoặc quản trị viên gỡ). Chủ ảnh vẫn thấy ảnh trong Thư viện.
ALTER TABLE images ADD COLUMN IF NOT EXISTS hidden_at     DATETIME     NULL;
ALTER TABLE images ADD COLUMN IF NOT EXISTS hidden_reason VARCHAR(100) NULL;

-- ═══════════════════════════════════════════════════════════════════
--  XÁC MINH EMAIL KHI ĐĂNG KÝ
-- ═══════════════════════════════════════════════════════════════════

-- email_verified DEFAULT 1: tài khoản có sẵn trước khi nâng cấp được coi là đã xác minh (không bị khóa ngoài).
-- register.php luôn ghi giá trị rõ ràng (0 khi bật xác minh email), nên chạy lại schema.sql nhiều lần không làm thay đổi ai.
ALTER TABLE users ADD COLUMN IF NOT EXISTS email_verified TINYINT(1) NOT NULL DEFAULT 1;

-- Chỉ lưu SHA-256 của mã trong liên kết email (lộ CSDL cũng không dùng lại được liên kết).
CREATE TABLE IF NOT EXISTS email_tokens (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT        NOT NULL,
    token_hash CHAR(64)   NOT NULL UNIQUE,
    expires_at DATETIME   NOT NULL,
    created_at TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_tokens_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ═══════════════════════════════════════════════════════════════════
--  KIỂM DUYỆT NỘI DUNG
-- ═══════════════════════════════════════════════════════════════════

-- Job bị chặn vì nội dung (thơ bị Gemini gắn cờ / ảnh bị safety checker chặn): mod_flag = nhóm vi phạm.
-- Khác lỗi hệ thống: vẫn tính vào hạn mức mỗi ngày và không tính vào "tỉ lệ lỗi" ở trang thống kê.
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS mod_flag VARCHAR(24) NULL;

-- Nhật ký các lần bị chặn, để quản trị viên xem ai hay gửi nội dung không phù hợp.
--   source: gemini = thơ bị gắn cờ | safety = ảnh bị bộ lọc ảnh chặn
CREATE TABLE IF NOT EXISTS moderation_log (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT          NOT NULL,
    job_id     INT          NULL,
    source     VARCHAR(10)  NOT NULL,
    category   VARCHAR(24)  NOT NULL,
    excerpt    VARCHAR(200) NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_modlog_time (created_at),
    INDEX idx_modlog_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

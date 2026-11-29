<?php
// Khởi tạo phiên đăng nhập cho MỌI trang: include file này thay cho session_start() + db.php.
//   - Đặt cờ bảo mật cho cookie phiên (HttpOnly, SameSite=Lax, Secure nếu đang chạy HTTPS).
//   - "Ghi nhớ đăng nhập": nếu phiên đã hết hạn nhưng trình duyệt còn cookie hợp lệ thì tự đăng nhập lại.
//
// Cách lưu cookie ghi nhớ (chuẩn selector + validator):
//   cookie = "selector:validator". CSDL chỉ lưu SHA-256 của validator, nên lộ CSDL cũng không dùng lại được cookie.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

const REMEMBER_COOKIE = 'thoviet_remember';
const REMEMBER_DAYS   = 30;

function is_https(): bool {
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

// Đường dẫn thư mục chứa app, ví dụ "/thoviet/" (cookie ghi nhớ chỉ gửi kèm cho app này).
function app_base_path(): string {
    $b = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $b === '' ? '/' : $b . '/';
}

function remember_cookie_set(string $value, int $expires): void {
    setcookie(REMEMBER_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => app_base_path(),
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// Tạo token mới cho user và gửi cookie. Lỗi (ví dụ chưa import schema.sql) chỉ ghi log, không chặn đăng nhập.
function remember_issue(PDO $pdo, int $user_id): void {
    try {
        remember_forget($pdo);                                   // bỏ token cũ của trình duyệt này (nếu có)
        $selector  = bin2hex(random_bytes(9));                   // 18 ký tự hex
        $validator = bin2hex(random_bytes(32));
        $expires   = time() + REMEMBER_DAYS * 86400;
        $pdo->prepare("DELETE FROM remember_tokens WHERE expires_at < NOW()")->execute();   // dọn token hết hạn
        $pdo->prepare("INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at) VALUES (?, ?, ?, ?)")
            ->execute([$user_id, $selector, hash('sha256', $validator), date('Y-m-d H:i:s', $expires)]);
        remember_cookie_set($selector . ':' . $validator, $expires);
    } catch (Throwable $e) {
        error_log('THOVIET remember_issue: ' . $e->getMessage());
    }
}

// Xóa token đang dùng (ở CSDL) và xóa cookie. Dùng khi đăng xuất.
function remember_forget(PDO $pdo): void {
    try {
        $raw = $_COOKIE[REMEMBER_COOKIE] ?? '';
        if ($raw !== '' && strpos($raw, ':') !== false) {
            $selector = explode(':', $raw, 2)[0];
            $pdo->prepare("DELETE FROM remember_tokens WHERE selector = ?")->execute([$selector]);
        }
    } catch (Throwable $e) {
        error_log('THOVIET remember_forget: ' . $e->getMessage());
    }
    if (isset($_COOKIE[REMEMBER_COOKIE])) {
        remember_cookie_set('', time() - 3600);
        unset($_COOKIE[REMEMBER_COOKIE]);
    }
}

// Phiên chưa đăng nhập mà có cookie hợp lệ → đăng nhập lại. Trả về true nếu thành công.
function remember_login(PDO $pdo): bool {
    $raw = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if ($raw === '' || strpos($raw, ':') === false) return false;
    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{18}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        remember_cookie_set('', time() - 3600);
        return false;
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT t.user_id, t.validator_hash, t.expires_at, u.username, u.email_verified
               FROM remember_tokens t JOIN users u ON u.id = t.user_id
              WHERE t.selector = ?"
        );
        $stmt->execute([$selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || strtotime($row['expires_at']) < time()) {
            remember_cookie_set('', time() - 3600);
            return false;
        }
        if (!hash_equals($row['validator_hash'], hash('sha256', $validator))) {
            // Đúng selector nhưng sai validator: nhiều khả năng cookie bị đánh cắp → thu hồi mọi token của tài khoản.
            $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?")->execute([$row['user_id']]);
            remember_cookie_set('', time() - 3600);
            return false;
        }
        if ((int)($row['email_verified'] ?? 1) === 0 && trim((string)env_value('SMTP_HOST', '')) !== ''
            && (string)env_value('REQUIRE_EMAIL_VERIFY', '1') !== '0') {
            return false;                       // email chưa xác minh thì không tự đăng nhập lại
        }
        session_regenerate_id(true);
        $_SESSION['user_id']  = (int)$row['user_id'];
        $_SESSION['username'] = $row['username'];
        return true;
    } catch (Throwable $e) {
        error_log('THOVIET remember_login: ' . $e->getMessage());
        return false;
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (empty($_SESSION['user_id'])) {
    remember_login($pdo);
}

// ──────────────────────────────────────────────────────────────
//  Các hàm dùng chung cho mọi trang
// ──────────────────────────────────────────────────────────────

// Ảnh mới lưu dạng tương đối ("outputs/poem_x.png") để đổi tên thư mục project không hỏng ảnh;
// ảnh cũ đã lưu đường dẫn đầy đủ ("/thoviet/outputs/…") thì giữ nguyên.
function image_public_url(string $stored): string {
    if ($stored === '') return '';
    if ($stored[0] === '/' || preg_match('#^https?://#i', $stored)) return $stored;
    return app_base_path() . ltrim($stored, '/');
}

// Luôn hỏi CSDL (không tin dữ liệu trong SESSION). Chưa chạy schema.sql (thiếu cột) → coi như không phải admin.
function is_admin(): bool {
    global $pdo;
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = false;
    if (!empty($_SESSION['user_id'])) {
        try {
            $st = $pdo->prepare("SELECT is_admin FROM users WHERE id = ?");
            $st->execute([$_SESSION['user_id']]);
            $cache = ((int)$st->fetchColumn() === 1);
        } catch (Throwable $e) {
            $cache = false;
        }
    }
    return $cache;
}

// Xóa file ảnh trên đĩa một cách an toàn (không cho thoát ra ngoài thư mục ảnh, không theo đường dẫn chứa "..").
// Ảnh cũ lưu "/thoviet/outputs/x.png" (tính từ gốc web); ảnh mới lưu "outputs/x.png" (tính từ thư mục app).
function remove_image_file(string $image_url): void {
    if ($image_url === '' || strpos($image_url, '..') !== false) return;
    $is_abs    = ($image_url[0] === '/');
    $file_path = $is_abs ? ($_SERVER['DOCUMENT_ROOT'] ?? '') . $image_url : __DIR__ . '/' . $image_url;
    $real_path = realpath($file_path);
    $real_root = realpath($is_abs ? ($_SERVER['DOCUMENT_ROOT'] ?? '') : __DIR__ . '/outputs');
    if ($real_path && $real_root && strpos($real_path, $real_root) === 0 && is_file($real_path)) {
        @unlink($real_path);
    }
}

require_once __DIR__ . '/nav.php';

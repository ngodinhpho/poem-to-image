<?php
// Chặn dò mật khẩu và đăng ký hàng loạt, dựa trên bảng login_attempts.
// Chỉ ghi nhận lần THẤT BẠI (đăng nhập) hoặc mọi lần thử (đăng ký). Mọi lỗi CSDL đều "fail-open" (ghi log, không chặn)
// để lỡ chưa import schema.sql thì người dùng vẫn đăng nhập được.

const LOGIN_WINDOW_SEC    = 900;    // đếm trong 15 phút gần nhất
const REGISTER_WINDOW_SEC = 3600;   // đăng ký: đếm trong 1 giờ
const REGISTER_LIMIT_IP   = 10;

// Chỉ tin REMOTE_ADDR (không tin X-Forwarded-For vì ai cũng giả được).
function client_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function attempt_key(string $username): string {
    return mb_substr(mb_strtolower(trim($username), 'UTF-8'), 0, 100, 'UTF-8');
}

// Số giây còn phải chờ nếu đã đạt $limit lần trong cửa sổ; 0 nếu chưa bị khóa.
function attempts_wait(PDO $pdo, string $kind, int $window_sec, int $limit, ?string $ip, ?string $username): int {
    $where  = "kind = ? AND created_at >= NOW() - INTERVAL " . (int)$window_sec . " SECOND";
    $params = [$kind];
    if ($ip !== null)       { $where .= " AND ip = ?";       $params[] = $ip; }
    if ($username !== null) { $where .= " AND username = ?"; $params[] = $username; }
    // Lần thử thứ $limit tính từ mới nhất; khi nó "già" quá cửa sổ thì hết khóa.
    $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM login_attempts WHERE $where ORDER BY id DESC LIMIT 1 OFFSET " . ((int)$limit - 1));
    $st->execute($params);
    $age = $st->fetchColumn();
    if ($age === false || $age === null) return 0;
    return max(1, $window_sec - (int)$age);
}

// Ba lớp: (tên + IP) ≥ 5 lần; (IP) ≥ 20 lần; (tên, mọi IP) ≥ 30 lần.
// Lớp 1 theo cặp (tên, IP) để kẻ xấu ở nơi khác không thể khóa tài khoản của bạn chỉ bằng cách đoán sai nhiều lần.
function login_block_seconds(PDO $pdo, string $ip, string $key): int {
    try {
        return max(
            attempts_wait($pdo, 'login', LOGIN_WINDOW_SEC, 5,  $ip,   $key),
            attempts_wait($pdo, 'login', LOGIN_WINDOW_SEC, 20, $ip,   null),
            attempts_wait($pdo, 'login', LOGIN_WINDOW_SEC, 30, null,  $key)
        );
    } catch (Throwable $e) {
        error_log('THOVIET login_block: ' . $e->getMessage());
        return 0;
    }
}

function login_fail(PDO $pdo, string $ip, string $key): void {
    try {
        $pdo->prepare("INSERT INTO login_attempts (kind, ip, username) VALUES ('login', ?, ?)")->execute([$ip, $key]);
        if (mt_rand(1, 20) === 1) {   // thỉnh thoảng dọn dữ liệu cũ hơn 1 ngày
            $pdo->exec("DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 1 DAY");
        }
    } catch (Throwable $e) {
        error_log('THOVIET login_fail: ' . $e->getMessage());
    }
}

function login_clear(PDO $pdo, string $ip, string $key): void {
    try {
        $pdo->prepare("DELETE FROM login_attempts WHERE kind = 'login' AND ip = ? AND username = ?")->execute([$ip, $key]);
    } catch (Throwable $e) {
        error_log('THOVIET login_clear: ' . $e->getMessage());
    }
}

function register_block_seconds(PDO $pdo, string $ip): int {
    try {
        return attempts_wait($pdo, 'register', REGISTER_WINDOW_SEC, REGISTER_LIMIT_IP, $ip, null);
    } catch (Throwable $e) {
        error_log('THOVIET register_block: ' . $e->getMessage());
        return 0;
    }
}

function register_record(PDO $pdo, string $ip): void {
    try {
        $pdo->prepare("INSERT INTO login_attempts (kind, ip, username) VALUES ('register', ?, '')")->execute([$ip]);
    } catch (Throwable $e) {
        error_log('THOVIET register_record: ' . $e->getMessage());
    }
}

function wait_text(int $seconds): string {
    $m = (int)ceil($seconds / 60);
    return $m <= 1 ? 'khoảng 1 phút' : "$m phút";
}

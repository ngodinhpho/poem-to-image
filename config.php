<?php
// Đọc file .env (cùng file mà ai_server.py dùng). KHÔNG đưa .env lên git / chia sẻ công khai.
// Lưu ý: không viết chú thích cùng dòng với giá trị (KEY=value # ghi chú) — PHP sẽ đọc cả phần ghi chú.
function env_value(string $key, $default = null) {
    static $env = null;
    if ($env === null) {
        $env = [];
        $file = __DIR__ . '/.env';
        if (is_readable($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $v] = explode('=', $line, 2);
                $v = trim($v);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $env[trim($k)] = $v;
            }
        }
    }
    if (isset($env[$key])) return $env[$key];
    $g = getenv($key);
    return $g !== false ? $g : $default;
}

// Múi giờ của PHP cho mọi giờ hiển thị (email "mật khẩu vừa được đổi", trang quản trị...).
// XAMPP mặc định đặt Europe/Berlin nên giờ in ra lệch 5-6 tiếng so với Việt Nam. Đổi bằng TIMEZONE trong .env nếu cần.
// LƯU Ý: hạn của mã xác minh/đặt lại mật khẩu KHÔNG phụ thuộc múi giờ PHP (tính bằng đồng hồ MySQL, xem mailer.php).
$__tz = trim((string)env_value('TIMEZONE', 'Asia/Ho_Chi_Minh'));
if ($__tz === '' || !@date_default_timezone_set($__tz)) {
    date_default_timezone_set('Asia/Ho_Chi_Minh');
}
unset($__tz);

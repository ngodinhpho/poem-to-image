<?php
// Công cụ chẩn đoán gửi email. CHỈ chạy trong dòng lệnh (không mở được qua trình duyệt).
//   cd D:\xampp\htdocs\thoviet
//   D:\xampp\php\php.exe test_mail.php dia-chi-nhan@gmail.com
// In ra cấu hình đang đọc được từ .env (che mật khẩu), gửi một email thử, và chỉ rõ chỗ sai nếu thất bại.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('error_log', stripos(PHP_OS, 'WIN') === 0 ? 'NUL' : '/dev/null');     // không in lặp lỗi ra màn hình
require __DIR__ . '/mailer.php';

$to = trim((string)($argv[1] ?? ''));
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Cách dùng:  php test_mail.php dia-chi-nhan@gmail.com\n");
    exit(2);
}

$host   = trim((string)env_value('SMTP_HOST', ''));
$port   = (string)env_value('SMTP_PORT', '');
$secure = strtolower(trim((string)env_value('SMTP_SECURE', 'tls')));
$user   = (string)env_value('SMTP_USER', '');
$pass   = (string)env_value('SMTP_PASS', '');
$from   = trim((string)env_value('MAIL_FROM', '')) ?: $user;
$verify = (string)env_value('SMTP_VERIFY_PEER', '1') !== '0';
$envfile = __DIR__ . DIRECTORY_SEPARATOR . '.env';

$line = fn($k, $v) => printf("  %-18s %s\n", $k, $v);
echo "== Cấu hình đọc được ==\n";
$line('Tệp .env', is_readable($envfile) ? $envfile : "KHÔNG ĐỌC ĐƯỢC ($envfile)");
$line('SMTP_HOST', $host !== '' ? $host : '(trống)');
$line('SMTP_PORT', $port !== '' ? $port : '(mặc định ' . ($secure === 'ssl' ? 465 : 587) . ')');
$line('SMTP_SECURE', $secure);
$line('SMTP_USER', $user !== '' ? $user : '(trống)');
$line('SMTP_PASS', $pass !== '' ? ('đã đặt, dài ' . strlen($pass) . ' ký tự') : '(trống)');
$line('MAIL_FROM', $from !== '' ? $from : '(trống)');
$line('APP_URL', (string)env_value('APP_URL', '') ?: '(trống: sẽ lấy từ trình duyệt)');
$line('Kiểm tra chứng chỉ', $verify ? 'bật' : 'TẮT (SMTP_VERIFY_PEER=0)');
$line('Tiện ích openssl', extension_loaded('openssl') ? 'có' : 'KHÔNG CÓ');
$line('File CA sẽ dùng', $verify ? (smtp_cafile() ?? '(mặc định của PHP/openssl.cafile trong php.ini)') : '(không dùng)');
$line('php.ini', (string)php_ini_loaded_file() ?: '(không có)');

echo "\n== Kiểm tra lỗi cấu hình thường gặp ==\n";
$hints = [];
if ($host === '') $hints[] = "SMTP_HOST đang trống: hệ thống chưa biết gửi thư qua đâu. Điền SMTP_HOST=smtp.gmail.com.";
if (!extension_loaded('openssl')) $hints[] = "PHP chưa bật openssl: mở php.ini, bỏ dấu ; trước extension=openssl rồi restart Apache.";
if ($user !== '' && preg_match('/^(ten|your|email|example)/i', $user)) $hints[] = "SMTP_USER trông như chữ mẫu ('$user'): thay bằng địa chỉ Gmail thật của bạn.";
if ($pass !== '' && preg_match('/(kytu|matkhau|your|password|xxxx)/i', $pass)) $hints[] = "SMTP_PASS trông như chữ mẫu: thay bằng Mật khẩu ứng dụng 16 ký tự do Google cấp.";
if (stripos($host, 'gmail') !== false) {
    $compact = preg_replace('/\s+/', '', $pass);
    if ($pass !== '' && $pass !== $compact) $hints[] = "SMTP_PASS có khoảng trắng: hãy xóa hết khoảng trắng (Google hiển thị 4 nhóm cho dễ đọc, nhưng nên dán liền).";
    if ($pass !== '' && strlen($compact) !== 16) $hints[] = "SMTP_PASS dài " . strlen($compact) . " ký tự, mật khẩu ứng dụng của Google luôn đúng 16 ký tự: có thể bạn đang dùng mật khẩu Gmail thường (không dùng được).";
    if ($user !== '' && stripos($user, '@') === false) $hints[] = "SMTP_USER phải là địa chỉ Gmail đầy đủ (có @gmail.com).";
    if (($port === '465' && $secure !== 'ssl') || (($port === '587' || $port === '') && $secure === 'ssl')) $hints[] = "Cổng và SMTP_SECURE không khớp: cổng 587 đi với SMTP_SECURE=tls; cổng 465 đi với SMTP_SECURE=ssl.";
    if ($secure === 'none') $hints[] = "Gmail bắt buộc mã hóa: đặt SMTP_SECURE=tls (cổng 587).";
}
echo $hints ? '  - ' . implode("\n  - ", $hints) . "\n" : "  (không thấy lỗi cấu hình rõ ràng)\n";

echo "\n== Gửi thử tới $to ==\n";
$t0 = microtime(true);
$r = send_mail($to, 'Thư thử từ THOVIET', "Nếu bạn đọc được thư này thì cấu hình gửi email đã đúng.\r\n\r\nTHOVIET");
printf("  Thời gian: %.1f giây\n", microtime(true) - $t0);
if ($r['ok']) {
    echo "  KẾT QUẢ: GỬI THÀNH CÔNG. Hãy mở hộp thư (kể cả Spam). Đăng ký/quên mật khẩu sẽ gửi được.\n";
    exit(0);
}
echo "  KẾT QUẢ: THẤT BẠI\n  Lý do: {$r['error']}\n\nGợi ý:\n";
$err = $r['error'];
$tips = [
    '/535|Username and Password not accepted|BadCredentials/i' => "Sai tên đăng nhập hoặc mật khẩu. Với Gmail phải dùng MẬT KHẨU ỨNG DỤNG (bật Xác minh 2 bước tại myaccount.google.com rồi tạo tại myaccount.google.com/apppasswords), không dùng mật khẩu đăng nhập Gmail.",
    '/534|5\.7\.9|Application-specific password/i' => "Google đòi Mật khẩu ứng dụng: bật Xác minh 2 bước rồi tạo mật khẩu ứng dụng như trên.",
    '/certificate|TLS/i' => "Lỗi chứng chỉ/TLS. Thử: (1) đặt SMTP_CAFILE=D:\\xampp\\apache\\bin\\curl-ca-bundle.crt trong .env (kiểm tra file có tồn tại), hoặc (2) tạm đặt SMTP_VERIFY_PEER=0 rồi chạy lại để xác nhận đúng là lỗi chứng chỉ.",
    '/Không kết nối|Connection (refused|timed out)|php_network_getaddresses|getaddrinfo/i' => "Không nối được tới máy chủ thư: kiểm tra mạng, SMTP_HOST/SMTP_PORT, và tường lửa/phần mềm diệt virus có chặn cổng 587 không (thử tạm tắt rồi chạy lại).",
    '/530|Authentication Required/i' => "Máy chủ yêu cầu đăng nhập: điền SMTP_USER và SMTP_PASS.",
    '/MAIL_FROM|địa chỉ email hợp lệ/i' => "Điền MAIL_FROM (hoặc SMTP_USER) là một địa chỉ email hợp lệ.",
];
$shown = false;
foreach ($tips as $re => $tip) if (preg_match($re, $err)) { echo "  - $tip\n"; $shown = true; }
if (!$shown) echo "  - Gửi nguyên dòng 'Lý do' ở trên cho người hỗ trợ.\n";
exit(1);

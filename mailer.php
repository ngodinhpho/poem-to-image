<?php
// Gửi email qua SMTP bằng PHP thuần (không cần Composer/thư viện ngoài) + xác minh email khi đăng ký.
//
// Cấu hình trong .env (xem .env.example). Chưa điền SMTP_HOST thì hệ thống tự TẮT xác minh email
// (đăng ký xong dùng được ngay như trước) — không làm hỏng việc đăng ký.
//
// Gmail: SMTP_HOST=smtp.gmail.com, SMTP_PORT=587, SMTP_SECURE=tls, SMTP_USER=<gmail>, SMTP_PASS=<MẬT KHẨU ỨNG DỤNG 16 ký tự>
//        (Tài khoản Google → Bảo mật → Xác minh 2 bước → Mật khẩu ứng dụng; mật khẩu Gmail thường không dùng được).
require_once __DIR__ . '/config.php';

const EMAIL_TOKEN_HOURS     = 24;    // liên kết xác minh có hiệu lực bao lâu
const EMAIL_RESEND_COOLDOWN = 60;    // giây giữa 2 lần gửi cho cùng một tài khoản
const EMAIL_MAX_PER_HOUR    = 5;     // số email xác minh tối đa mỗi giờ cho một tài khoản
const UNVERIFIED_KEEP_DAYS  = 3;     // tài khoản không xác minh sau ngần này ngày sẽ bị dọn (nhả lại tên/email)

function mail_enabled(): bool {
    return trim((string)env_value('SMTP_HOST', '')) !== '';
}

// Bắt buộc xác minh khi: đã cấu hình SMTP và không đặt REQUIRE_EMAIL_VERIFY=0.
function email_verification_enabled(): bool {
    return mail_enabled() && (string)env_value('REQUIRE_EMAIL_VERIFY', '1') !== '0';
}

// Địa chỉ gốc của app để đặt vào liên kết trong email, ví dụ http://localhost/thoviet
// KHÔNG tin Host header của người gửi yêu cầu khi có thể: đặt APP_URL trong .env khi chạy thật.
function app_url(): string {
    $u = trim((string)env_value('APP_URL', ''));
    if ($u !== '') return rtrim($u, '/');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $base;
}

function mask_email(string $email): string {
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    $head = mb_substr($name, 0, 1, 'UTF-8');
    return $head . str_repeat('*', max(2, min(6, mb_strlen($name, 'UTF-8') - 1))) . '@' . $domain;
}

// ──────────────────────────────────────────────────────────────
//  Máy khách SMTP tối giản (EHLO, STARTTLS/SSL, AUTH LOGIN/PLAIN, MAIL/RCPT/DATA)
// ──────────────────────────────────────────────────────────────

// File chứng chỉ gốc (CA) để kiểm tra chứng chỉ của máy chủ thư. PHP trên Windows/XAMPP thường KHÔNG có sẵn
// (php.ini để trống openssl.cafile) nên gửi qua Gmail lỗi "certificate verify failed". Thứ tự: SMTP_CAFILE trong .env →
// openssl.cafile trong php.ini (PHP tự dùng, ta không can thiệp) → tự dò file CA đi kèm XAMPP.
function smtp_cafile(): ?string {
    $given = trim((string)env_value('SMTP_CAFILE', ''));
    if ($given !== '') return $given;
    $ini = (string)ini_get('openssl.cafile');
    if ($ini !== '' && is_file($ini)) return null;
    $bases = array_unique(array_filter([dirname(__DIR__, 2), dirname(PHP_BINARY), dirname(PHP_BINARY, 2), dirname(PHP_BINARY, 3)]));
    foreach ($bases as $b) {
        foreach (['apache/bin/curl-ca-bundle.crt', 'curl-ca-bundle.crt', 'php/extras/ssl/cacert.pem', 'extras/ssl/cacert.pem'] as $sub) {
            $f = $b . '/' . $sub;
            if (is_file($f)) return $f;
        }
    }
    return null;
}

function _smtp_read($fp): array {
    $text = ''; $code = 0;
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        $code = (int)substr($line, 0, 3);
        if (strlen($line) < 4 || $line[3] === ' ') break;      // dòng cuối của phản hồi nhiều dòng
    }
    return [$code, trim($text)];
}

function _smtp_cmd($fp, string $cmd, array $ok, bool $secret = false): string {
    if ($cmd !== '') fwrite($fp, $cmd . "\r\n");
    [$code, $text] = _smtp_read($fp);
    if (!in_array($code, $ok, true)) {
        // Lệnh chứa thông tin đăng nhập (tên đăng nhập/mật khẩu dạng base64) tuyệt đối không được lọt vào thông báo lỗi/log
        $shown = $secret ? '(thông tin đăng nhập)' : $cmd;
        throw new RuntimeException("SMTP [$shown] -> $code $text");
    }
    return $text;
}

function _mime_header(string $s): string {
    $s = str_replace(["\r", "\n"], ' ', $s);                    // chặn chèn thêm header qua xuống dòng
    return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function _b64_part(string $s): string {
    return chunk_split(base64_encode($s), 76, "\r\n");
}

// Trả về ['ok' => bool, 'error' => string]. Chi tiết lỗi chỉ để ghi log, không hiện cho người dùng.
function send_mail(string $to, string $subject, string $text, ?string $html = null): array {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) return ['ok' => false, 'error' => 'Địa chỉ nhận không hợp lệ'];
    if (!mail_enabled()) return ['ok' => false, 'error' => 'Chưa cấu hình SMTP_HOST trong .env'];

    $host   = trim((string)env_value('SMTP_HOST'));
    $secure = strtolower(trim((string)env_value('SMTP_SECURE', 'tls')));          // tls (STARTTLS, cổng 587) | ssl (cổng 465) | none
    $port   = (int)env_value('SMTP_PORT', $secure === 'ssl' ? 465 : 587);
    $user   = (string)env_value('SMTP_USER', '');
    $pass   = (string)env_value('SMTP_PASS', '');
    $from   = trim((string)env_value('MAIL_FROM', '')) ?: $user;
    $fname  = trim((string)env_value('MAIL_FROM_NAME', 'THOVIET'));
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'MAIL_FROM/SMTP_USER chưa phải địa chỉ email hợp lệ'];

    $verify = (string)env_value('SMTP_VERIFY_PEER', '1') !== '0';
    $ssl = ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'peer_name' => $host, 'SNI_enabled' => true];
    if ($verify && ($cafile = smtp_cafile()) !== null) $ssl['cafile'] = $cafile;
    $ctx = stream_context_create(['ssl' => $ssl]);

    $fp = null;
    try {
        $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $fp = @stream_socket_client($target, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) throw new RuntimeException("Không kết nối được $target: $errstr ($errno)");
        stream_set_timeout($fp, 15);

        _smtp_cmd($fp, '', [220]);
        $ehlo_name = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)gethostname()) ?: 'localhost';
        $caps = _smtp_cmd($fp, "EHLO $ehlo_name", [250]);

        if ($secure === 'tls') {
            _smtp_cmd($fp, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $why = trim((string)(error_get_last()['message'] ?? ''));
                throw new RuntimeException('Bắt tay TLS thất bại' . ($why !== '' ? " ($why)" : '')
                    . '. Nếu là lỗi chứng chỉ (certificate verify failed) trên XAMPP/Windows: đặt SMTP_CAFILE=<đường dẫn curl-ca-bundle.crt> trong .env, '
                    . 'hoặc tạm đặt SMTP_VERIFY_PEER=0 để thử');
            }
            $caps = _smtp_cmd($fp, "EHLO $ehlo_name", [250]);
        }

        if ($user !== '') {
            if (stripos($caps, 'AUTH') !== false && stripos($caps, 'LOGIN') === false && stripos($caps, 'PLAIN') !== false) {
                _smtp_cmd($fp, 'AUTH PLAIN ' . base64_encode("\0$user\0$pass"), [235], true);
            } else {
                _smtp_cmd($fp, 'AUTH LOGIN', [334], true);
                _smtp_cmd($fp, base64_encode($user), [334], true);
                _smtp_cmd($fp, base64_encode($pass), [235], true);
            }
        }

        _smtp_cmd($fp, "MAIL FROM:<$from>", [250]);
        _smtp_cmd($fp, "RCPT TO:<$to>", [250, 251]);
        _smtp_cmd($fp, 'DATA', [354]);

        $boundary = '=_tv_' . bin2hex(random_bytes(12));
        $domain = substr(strrchr($from, '@'), 1);
        $head = [
            'Date: ' . date('r'),
            'From: ' . _mime_header($fname) . " <$from>",
            "To: <$to>",
            'Subject: ' . _mime_header($subject),
            'Message-ID: <' . bin2hex(random_bytes(10)) . "@$domain>",
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
        ];
        if ($html !== null) {
            $head[] = "Content-Type: multipart/alternative; boundary=\"$boundary\"";
            $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . _b64_part($text)
                  . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . _b64_part($html)
                  . "--$boundary--\r\n";
        } else {
            $head[] = 'Content-Type: text/plain; charset=UTF-8';
            $head[] = 'Content-Transfer-Encoding: base64';
            $body = _b64_part($text);
        }
        // Base64 không có dòng nào bắt đầu bằng "." nên không cần "dot-stuffing"; vẫn kết thúc bằng <CRLF>.<CRLF>
        fwrite($fp, implode("\r\n", $head) . "\r\n\r\n" . $body . "\r\n.\r\n");
        _smtp_cmd($fp, '', [250]);
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        if (is_resource($fp)) @fclose($fp);
        error_log('THOVIET mail: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// ──────────────────────────────────────────────────────────────
//  Mã xác minh email
// ──────────────────────────────────────────────────────────────

// Tạo mã mới và gửi email. Trả về: 'sent' | 'cooldown' | 'limited' | 'failed' | 'disabled'.
function send_verification_email(PDO $pdo, int $user_id, string $email, string $username): string {
    if (!email_verification_enabled()) return 'disabled';
    try {
        $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()), COUNT(CASE WHEN created_at >= NOW() - INTERVAL 1 HOUR THEN 1 END)
                               FROM email_tokens WHERE user_id = ?");
        $st->execute([$user_id]);
        [$since, $last_hour] = $st->fetch(PDO::FETCH_NUM);
        if ($since !== null && (int)$since < EMAIL_RESEND_COOLDOWN) return 'cooldown';
        if ((int)$last_hour >= EMAIL_MAX_PER_HOUR) return 'limited';

        $token = bin2hex(random_bytes(32));
        $pdo->prepare("DELETE FROM email_tokens WHERE expires_at < NOW()")->execute();
        // Hạn dùng tính bằng đồng hồ MySQL (NOW()), KHÔNG dùng date() của PHP: nếu PHP và MySQL khác múi giờ
        // (XAMPP mặc định Europe/Berlin, MySQL theo giờ Windows) thì mã ngắn hạn bị lưu với hạn đã trôi qua và dùng không được.
        $pdo->prepare("INSERT INTO email_tokens (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL " . (int)(EMAIL_TOKEN_HOURS * 60) . " MINUTE)")
            ->execute([$user_id, hash('sha256', $token)]);
    } catch (Throwable $e) {
        error_log('THOVIET send_verification_email: ' . $e->getMessage());
        return 'failed';
    }

    $link = app_url() . '/verify_email.php?t=' . $token;
    $hours = EMAIL_TOKEN_HOURS;
    $text = "Xin chào $username,\r\n\r\nCảm ơn bạn đã đăng ký THOVIET. Bấm vào liên kết dưới đây để xác minh địa chỉ email và kích hoạt tài khoản:\r\n\r\n$link\r\n\r\n"
          . "Liên kết có hiệu lực trong $hours giờ. Nếu bạn không đăng ký tài khoản này, hãy bỏ qua email này.\r\n\r\nTHOVIET";
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#4a3b32">'
          . '<p>Xin chào <strong>' . $e($username) . '</strong>,</p>'
          . '<p>Cảm ơn bạn đã đăng ký THOVIET. Bấm nút dưới đây để xác minh địa chỉ email và kích hoạt tài khoản.</p>'
          . '<p><a href="' . $e($link) . '" style="display:inline-block;background:#cd853f;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;font-weight:bold">Xác minh email</a></p>'
          . '<p>Nếu nút không bấm được, hãy dán liên kết này vào trình duyệt:<br><span style="word-break:break-all">' . $e($link) . '</span></p>'
          . '<p style="color:#8c7e75">Liên kết có hiệu lực trong ' . $hours . ' giờ. Nếu bạn không đăng ký tài khoản này, hãy bỏ qua email này.</p></div>';

    $r = send_mail($email, 'Xác minh email tài khoản THOVIET', $text, $html);
    return $r['ok'] ? 'sent' : 'failed';
}

// Kiểm tra mã trong liên kết; đúng thì đánh dấu đã xác minh. Trả về user_id hoặc null.
// Cố ý KHÔNG xóa mã sau khi dùng: một số phần mềm quét email tự mở liên kết trước người dùng và sẽ làm mã "cháy".
// Mã chỉ làm một việc vô hại (đặt email_verified = 1) nên dùng lại trong hạn là an toàn.
function verify_email_token(PDO $pdo, string $token): ?int {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $pdo->prepare("SELECT user_id FROM email_tokens WHERE token_hash = ? AND expires_at > NOW()");
    $st->execute([hash('sha256', $token)]);
    $uid = $st->fetchColumn();
    if ($uid === false) return null;
    $pdo->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([(int)$uid]);
    return (int)$uid;
}

// Dọn tài khoản đăng ký nhưng không bao giờ xác minh (để nhả lại tên đăng nhập/email cho người gõ nhầm).
function purge_unverified_users(PDO $pdo): void {
    try {
        $days = (int)UNVERIFIED_KEEP_DAYS;
        $ids = $pdo->query("SELECT id FROM users WHERE email_verified = 0 AND created_at < NOW() - INTERVAL $days DAY")->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) return;
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM email_tokens WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in) AND email_verified = 0");
    } catch (Throwable $e) {
        error_log('THOVIET purge_unverified: ' . $e->getMessage());
    }
}

// ──────────────────────────────────────────────────────────────
//  Quên mật khẩu (đặt lại qua email)
// ──────────────────────────────────────────────────────────────

const PASSWORD_RESET_MINUTES      = 30;   // liên kết đặt lại có hiệu lực bao lâu
const PASSWORD_RESET_COOLDOWN     = 60;   // giây giữa 2 email cho cùng một tài khoản
const PASSWORD_RESET_MAX_PER_HOUR = 5;    // số email đặt lại tối đa mỗi giờ cho một tài khoản (chống dội thư vào hộp thư người khác)

// Trả lời trình duyệt NGAY rồi mới tiếp tục chạy phần còn lại (gửi email mất 1-3 giây).
// Lý do: nếu chỉ email có thật mới chậm, người ngoài đo thời gian phản hồi sẽ biết email nào đã đăng ký.
// Gọi sau khi đã in xong toàn bộ trang; trang phải được bọc trong ob_start() từ đầu script.
function finish_response_early(): void {
    ignore_user_abort(true);
    @set_time_limit(60);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();     // nhả khóa session để người dùng bấm tiếp không bị kẹt
    if (function_exists('fastcgi_finish_request')) {                          // PHP-FPM
        fastcgi_finish_request();
        return;
    }
    if (!headers_sent() && !ini_get('zlib.output_compression') && ob_get_level() > 0) {
        header('Content-Length: ' . ob_get_length());
        header('Connection: close');
    }
    while (ob_get_level() > 0) ob_end_flush();
    flush();
}

// Tạo mã và gửi email đặt lại mật khẩu. Trả về: 'sent' | 'cooldown' | 'limited' | 'failed'.
// Các mã cũ còn hạn KHÔNG bị hủy khi gửi mã mới (để kẻ xấu spam yêu cầu không làm liên kết thật của bạn mất hiệu lực);
// tất cả bị xóa khi đặt lại/đổi mật khẩu thành công.
function send_password_reset_email(PDO $pdo, int $user_id, string $email, string $username): string {
    try {
        $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()), COUNT(CASE WHEN created_at >= NOW() - INTERVAL 1 HOUR THEN 1 END)
                               FROM password_resets WHERE user_id = ?");
        $st->execute([$user_id]);
        [$since, $last_hour] = $st->fetch(PDO::FETCH_NUM);
        if ($since !== null && (int)$since < PASSWORD_RESET_COOLDOWN) return 'cooldown';
        if ((int)$last_hour >= PASSWORD_RESET_MAX_PER_HOUR) return 'limited';

        $token = bin2hex(random_bytes(32));
        $pdo->prepare("DELETE FROM password_resets WHERE expires_at < NOW()")->execute();
        // Hạn tính bằng đồng hồ MySQL (cùng đồng hồ dùng để kiểm tra hạn ở find_valid_reset) — không phụ thuộc múi giờ PHP.
        $pdo->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL " . (int)PASSWORD_RESET_MINUTES . " MINUTE)")
            ->execute([$user_id, hash('sha256', $token)]);
    } catch (Throwable $e) {
        error_log('THOVIET send_password_reset_email: ' . $e->getMessage());
        return 'failed';
    }

    $link = app_url() . '/reset_password.php?t=' . $token;
    $min = PASSWORD_RESET_MINUTES;
    $text = "Xin chào $username,\r\n\r\nChúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản THOVIET của bạn. Bấm vào liên kết dưới đây để đặt mật khẩu mới:\r\n\r\n$link\r\n\r\n"
          . "Liên kết có hiệu lực trong $min phút và chỉ dùng cho việc đặt lại mật khẩu.\r\n"
          . "Nếu bạn KHÔNG yêu cầu, hãy bỏ qua email này: mật khẩu hiện tại của bạn vẫn an toàn và không bị thay đổi.\r\n\r\nTHOVIET";
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#4a3b32">'
          . '<p>Xin chào <strong>' . $e($username) . '</strong>,</p>'
          . '<p>Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản THOVIET của bạn.</p>'
          . '<p><a href="' . $e($link) . '" style="display:inline-block;background:#cd853f;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;font-weight:bold">Đặt mật khẩu mới</a></p>'
          . '<p>Nếu nút không bấm được, hãy dán liên kết này vào trình duyệt:<br><span style="word-break:break-all">' . $e($link) . '</span></p>'
          . '<p style="color:#8c7e75">Liên kết có hiệu lực trong ' . $min . ' phút. Nếu bạn <strong>không</strong> yêu cầu, hãy bỏ qua email này: mật khẩu hiện tại của bạn vẫn an toàn.</p></div>';

    $r = send_mail($email, 'Đặt lại mật khẩu THOVIET', $text, $html);
    return $r['ok'] ? 'sent' : 'failed';
}

// Kiểm tra mã trong liên kết: trả về hàng người dùng (id, username, email) nếu mã đúng và còn hạn; ngược lại null.
// KHÔNG tiêu hao mã (mã chỉ hết giá trị khi đặt lại xong hoặc hết hạn), vì phần mềm quét email hay mở trước liên kết.
function find_valid_reset(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $pdo->prepare("SELECT u.id, u.username, u.email FROM password_resets r JOIN users u ON u.id = r.user_id
                          WHERE r.token_hash = ? AND r.expires_at > NOW()");
    $st->execute([hash('sha256', $token)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Đổi mật khẩu + dọn: xóa MỌI mã đặt lại của người này, hủy "ghi nhớ đăng nhập" trên mọi thiết bị, mở khóa đăng nhập sai.
// Gọi cả khi đặt lại qua email lẫn khi đổi mật khẩu trong trang Tài khoản.
function set_new_password(PDO $pdo, int $user_id, string $username, string $new_password): void {
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($new_password, PASSWORD_DEFAULT), $user_id]);
        $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$user_id]);
        $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?")->execute([$user_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    try {   // mở khóa đăng nhập sai (không quan trọng nên lỗi ở đây không làm hỏng việc đổi mật khẩu)
        $pdo->prepare("DELETE FROM login_attempts WHERE kind = 'login' AND username = ?")
            ->execute([mb_substr(mb_strtolower(trim($username), 'UTF-8'), 0, 100, 'UTF-8')]);
    } catch (Throwable $e) {
        error_log('THOVIET set_new_password unlock: ' . $e->getMessage());
    }
}

// Email báo "mật khẩu vừa được đổi" (để chủ tài khoản biết nếu người khác đã đổi). Im lặng bỏ qua khi chưa cấu hình SMTP.
function send_password_changed_notice(string $email, string $username, string $ip, string $how): void {
    if (!mail_enabled()) return;
    $when = date('H:i d/m/Y');
    $text = "Xin chào $username,\r\n\r\nMật khẩu tài khoản THOVIET của bạn vừa được $how lúc $when (địa chỉ IP: $ip).\r\n\r\n"
          . "Nếu chính bạn thực hiện, bạn không cần làm gì thêm.\r\n"
          . "Nếu KHÔNG phải bạn: hãy dùng \"Quên mật khẩu?\" ở trang đăng nhập để đặt lại ngay và liên hệ quản trị viên.\r\n\r\nTHOVIET";
    send_mail($email, 'Mật khẩu THOVIET của bạn vừa được đổi', $text);
}

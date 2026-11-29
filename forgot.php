<?php
// Quên mật khẩu: nhập email → nhận liên kết đặt lại (hiệu lực 30 phút).
// Chưa cấu hình SMTP thì hiện hướng dẫn nhờ quản trị viên cấp mật khẩu tạm như trước.
//
// Bảo mật:
//  - LUÔN trả lời cùng một câu dù email có tồn tại hay không (không cho dò xem email nào đã đăng ký);
//  - gửi email SAU KHI đã trả lời trình duyệt, để thời gian phản hồi cũng không lộ email có tồn tại hay không;
//  - giới hạn số lần yêu cầu theo IP; mỗi tài khoản có thời gian chờ + trần số email mỗi giờ (xem mailer.php).
ob_start();
require 'auth.php';
require_once 'security.php';
require_once 'mailer.php';

if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

const RESET_REQ_WINDOW_SEC = 3600;
const RESET_REQ_LIMIT_IP   = 10;       // số yêu cầu tối đa mỗi giờ từ một IP

$error = '';
$done  = false;                        // đã nhận yêu cầu hợp lệ → hiện câu trả lời trung tính
$job   = null;                         // việc gửi email sẽ làm SAU khi trả lời trình duyệt
$email_in = '';

if (mail_enabled() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        die('Yêu cầu không hợp lệ, vui lòng tải lại trang (F5) và thử lại.');
    }
    $email_in = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 100, 'UTF-8');
    $ip = client_ip();

    $wait = 0;
    try { $wait = attempts_wait($pdo, 'reset', RESET_REQ_WINDOW_SEC, RESET_REQ_LIMIT_IP, $ip, null); }
    catch (Throwable $e) { error_log('THOVIET forgot limit: ' . $e->getMessage()); }

    if ($wait > 0) {
        $error = 'Bạn đã yêu cầu quá nhiều lần. Vui lòng thử lại sau ' . wait_text($wait) . '.';
    } elseif (!filter_var($email_in, FILTER_VALIDATE_EMAIL)) {
        $error = 'Vui lòng nhập một địa chỉ email hợp lệ.';
    } else {
        try {   // mọi lần gửi biểu mẫu hợp lệ đều được đếm, kể cả email không tồn tại
            $pdo->prepare("INSERT INTO login_attempts (kind, ip, username) VALUES ('reset', ?, '')")->execute([$ip]);
            $st = $pdo->prepare("SELECT id, username, email, email_verified FROM users WHERE email = ?");
            $st->execute([$email_in]);
            if ($u = $st->fetch(PDO::FETCH_ASSOC)) {
                // Email chưa xác minh: gửi lại email XÁC MINH thay vì đặt lại mật khẩu (tài khoản chưa kích hoạt thì chưa có gì để đặt lại)
                $kind = (email_verification_enabled() && (int)$u['email_verified'] === 0) ? 'verify' : 'reset';
                $job = ['kind' => $kind, 'id' => (int)$u['id'], 'email' => (string)$u['email'], 'username' => (string)$u['username']];
            }
        } catch (Throwable $e) {
            error_log('THOVIET forgot: ' . $e->getMessage());     // lỗi CSDL (chưa import schema.sql?) vẫn trả lời trung tính
        }
        $done = true;
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Quên mật khẩu</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="auth-layout">

    <?php render_nav(''); ?>

    <div class="auth-container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <h1 class="auth-title">Quên mật khẩu?</h1>

                <?php if (!mail_enabled()): ?>
                    <p class="auth-subtitle">Hệ thống chưa gửi được email nên chưa thể tự đặt lại mật khẩu cho bạn.</p>
                    <ol class="forgot-steps">
                        <li>Liên hệ <strong>quản trị viên</strong> của hệ thống và cho biết tên đăng nhập hoặc email bạn đã đăng ký.</li>
                        <li>Quản trị viên sẽ cấp cho bạn một <strong>mật khẩu tạm</strong> (chỉ hiện một lần cho họ).</li>
                        <li>Đăng nhập bằng mật khẩu tạm, rồi vào mục <strong>Tài khoản → Đổi mật khẩu</strong> để đặt mật khẩu của riêng bạn ngay.</li>
                    </ol>

                <?php elseif ($done): ?>
                    <p class="auth-subtitle">Kiểm tra hộp thư của bạn</p>
                    <?php /* .alert là flex: nội dung phải nằm trong MỘT phần tử con, nếu không chữ và <strong> bị tách thành các cột */ ?>
                    <div class="alert alert-success"><span>Nếu email <strong><?= htmlspecialchars($email_in) ?></strong> đã đăng ký tài khoản, chúng tôi vừa gửi hướng dẫn đặt lại mật khẩu tới đó. Liên kết có hiệu lực <?= PASSWORD_RESET_MINUTES ?> phút.</span></div>
                    <ol class="forgot-steps">
                        <li>Mở email từ THOVIET (nhớ xem cả thư mục <strong>Spam</strong>/Quảng cáo).</li>
                        <li>Bấm <strong>Đặt mật khẩu mới</strong> và nhập mật khẩu mới.</li>
                        <li>Không thấy email sau vài phút? Kiểm tra lại địa chỉ rồi thử lại.</li>
                    </ol>

                <?php else: ?>
                    <p class="auth-subtitle">Nhập email đã đăng ký, chúng tôi sẽ gửi liên kết để đặt mật khẩu mới.</p>
                    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
                    <form method="POST" action="forgot.php" class="auth-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <div class="input-group">
                            <label for="fp_email">Email</label>
                            <input type="email" id="fp_email" name="email" required maxlength="100" autocomplete="email" value="<?= htmlspecialchars($email_in) ?>">
                        </div>
                        <button type="submit" class="btn-auth-submit">GỬI LIÊN KẾT ĐẶT LẠI</button>
                    </form>
                <?php endif; ?>

                <p class="auth-footer">
                    <a href="login.php" class="auth-link">← Quay lại đăng nhập</a>
                </p>
            </div>
        </div>
    </div>
</body>
</html>
<?php
// Gửi email SAU khi đã trả lời xong (xem finish_response_early trong mailer.php).
if ($job !== null) {
    finish_response_early();
    if ($job['kind'] === 'verify') {
        send_verification_email($pdo, $job['id'], $job['email'], $job['username']);
    } else {
        send_password_reset_email($pdo, $job['id'], $job['email'], $job['username']);
    }
}

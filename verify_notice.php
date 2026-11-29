<?php
// Hướng dẫn sau khi đăng ký / khi đăng nhập mà email chưa xác minh. Cho phép gửi lại email xác minh.
// Chỉ vào được khi vừa đăng ký xong hoặc vừa nhập ĐÚNG mật khẩu (thông tin nằm trong SESSION), nên không dùng để dò email.
require 'auth.php';
require_once 'mailer.php';

$p = $_SESSION['verify_pending'] ?? null;
if (!is_array($p) || empty($p['uid'])) { header('Location: login.php'); exit(); }
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

$uid = (int)$p['uid'];
$status = (string)($_GET['r'] ?? '');

// Tài khoản đã được xác minh trong lúc chờ (hoặc quản trị viên xác minh giúp) → về trang đăng nhập
$st = $pdo->prepare("SELECT email_verified, email, username FROM users WHERE id = ?");
$st->execute([$uid]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) { unset($_SESSION['verify_pending']); header('Location: register.php'); exit(); }
if ((int)$row['email_verified'] === 1 || !email_verification_enabled()) {
    unset($_SESSION['verify_pending']);
    header('Location: login.php?verified=1'); exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        die('Yêu cầu không hợp lệ, vui lòng tải lại trang (F5) và thử lại.');
    }
    $status = 'again_' . send_verification_email($pdo, $uid, (string)$row['email'], (string)$row['username']);
}

$messages = [
    'sent'            => ['ok',  'Chúng tôi đã gửi email xác minh. Hãy mở hộp thư (kể cả mục Spam) và bấm vào liên kết trong email.'],
    'login'           => ['err', 'Tài khoản của bạn chưa được xác minh email. Hãy bấm liên kết trong email xác minh, hoặc gửi lại email mới bên dưới.'],
    'failed'          => ['err', 'Tài khoản đã được tạo nhưng hệ thống chưa gửi được email. Hãy bấm "Gửi lại email" sau ít phút; nếu vẫn lỗi, liên hệ quản trị viên.'],
    'again_sent'      => ['ok',  'Đã gửi lại email xác minh. Liên kết trước đó không còn cần thiết.'],
    'again_cooldown'  => ['err', 'Bạn vừa yêu cầu gửi email. Vui lòng đợi khoảng ' . EMAIL_RESEND_COOLDOWN . ' giây rồi thử lại.'],
    'again_limited'   => ['err', 'Bạn đã yêu cầu gửi quá nhiều email trong một giờ. Vui lòng thử lại sau.'],
    'again_failed'    => ['err', 'Chưa gửi được email. Vui lòng thử lại sau ít phút hoặc liên hệ quản trị viên.'],
];
$msg = $messages[$status] ?? ['ok', 'Vui lòng xác minh email để kích hoạt tài khoản.'];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Xác minh email</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="auth-layout">

    <?php render_nav(''); ?>

    <div class="auth-container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <h1 class="auth-title">Xác minh email</h1>
                <p class="auth-subtitle">Email xác minh được gửi tới <strong><?= htmlspecialchars(mask_email((string)$row['email'])) ?></strong></p>

                <div class="alert <?= $msg[0] === 'ok' ? 'alert-success' : 'alert-error' ?>"><?= htmlspecialchars($msg[1]) ?></div>

                <ol class="forgot-steps">
                    <li>Mở email từ THOVIET (kiểm tra cả thư mục Spam/Quảng cáo).</li>
                    <li>Bấm nút <strong>Xác minh email</strong>. Liên kết có hiệu lực <?= EMAIL_TOKEN_HOURS ?> giờ.</li>
                    <li>Quay lại đây và đăng nhập.</li>
                </ol>

                <form method="POST" action="verify_notice.php" class="auth-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <button type="submit" class="btn-auth-submit">GỬI LẠI EMAIL XÁC MINH</button>
                </form>

                <p class="auth-footer">
                    <a href="login.php" class="auth-link">Về trang đăng nhập</a>
                </p>
            </div>
        </div>
    </div>
</body>
</html>

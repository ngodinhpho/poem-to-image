<?php
// Trang đích của liên kết trong email: /verify_email.php?t=<mã>
require 'auth.php';
require_once 'mailer.php';

$ok = false;
$token = (string)($_GET['t'] ?? '');
try {
    $ok = verify_email_token($pdo, $token) !== null;
} catch (Throwable $e) {
    error_log('THOVIET verify_email: ' . $e->getMessage());
}
if ($ok) unset($_SESSION['verify_pending']);
if (!$ok) http_response_code(400);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>THOVIET - Xác minh email</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="auth-layout">

    <?php render_nav(''); ?>

    <div class="auth-container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <?php if ($ok): ?>
                    <h1 class="auth-title">Đã xác minh email</h1>
                    <p class="auth-subtitle">Tài khoản của bạn đã được kích hoạt.</p>
                    <a href="login.php?verified=1" class="btn-auth-submit" style="display:block;text-align:center;text-decoration:none;">ĐĂNG NHẬP</a>
                <?php else: ?>
                    <h1 class="auth-title">Liên kết không dùng được</h1>
                    <p class="auth-subtitle">Liên kết xác minh không đúng hoặc đã hết hạn.</p>
                    <p class="auth-footer">Hãy đăng nhập bằng tài khoản của bạn: hệ thống sẽ cho phép gửi lại email xác minh mới.</p>
                    <a href="login.php" class="btn-auth-submit" style="display:block;text-align:center;text-decoration:none;">VỀ TRANG ĐĂNG NHẬP</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>

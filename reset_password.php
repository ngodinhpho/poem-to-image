<?php
// Trang đích của liên kết trong email: /reset_password.php?t=<mã>. Mở liên kết chỉ HIỆN biểu mẫu;
// mật khẩu chỉ đổi khi bấm nút gửi (nên phần mềm quét email tự mở liên kết cũng không làm gì được).
ob_start();
require 'auth.php';
require_once 'security.php';
require_once 'mailer.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');          // mã nằm trong URL: không để lộ qua header Referer
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$user = null;
try { $user = find_valid_reset($pdo, $token); }
catch (Throwable $e) { error_log('THOVIET reset find: ' . $e->getMessage()); }

$error = '';
$notice = null;       // thông báo "mật khẩu đã đổi" gửi SAU khi chuyển hướng

if ($user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $error = 'Phiên làm việc không hợp lệ, vui lòng tải lại trang.';
    } elseif (strlen($new) < 8)      $error = 'Mật khẩu mới phải có ít nhất 8 ký tự!';
    elseif (strlen($new) > 72)       $error = 'Mật khẩu mới tối đa 72 ký tự!';
    elseif ($new !== $confirm)       $error = 'Mật khẩu xác nhận không khớp!';
    else {
        try {
            set_new_password($pdo, (int)$user['id'], (string)$user['username'], $new);
            $notice = ['email' => (string)$user['email'], 'username' => (string)$user['username'], 'ip' => client_ip()];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: login.php?reset=1');
            finish_response_early();
            send_password_changed_notice($notice['email'], $notice['username'], $notice['ip'], 'đặt lại qua email');
            exit();
        } catch (Throwable $e) {
            error_log('THOVIET reset: ' . $e->getMessage());
            $error = 'Không đổi được mật khẩu, vui lòng thử lại sau.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>THOVIET - Đặt lại mật khẩu</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="auth-layout">

    <?php render_nav(''); ?>

    <div class="auth-container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <?php if ($user): ?>
                    <h1 class="auth-title">Đặt mật khẩu mới</h1>
                    <p class="auth-subtitle">Tài khoản: <strong><?= htmlspecialchars((string)$user['username']) ?></strong></p>
                    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
                    <form method="POST" action="reset_password.php" class="auth-form" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="t" value="<?= htmlspecialchars($token) ?>">
                        <div class="input-group"><label for="rp_new">Mật khẩu mới (8–72 ký tự)</label><input type="password" id="rp_new" name="new_password" required minlength="8" maxlength="72" autocomplete="new-password" autofocus></div>
                        <div class="input-group"><label for="rp_conf">Nhập lại mật khẩu mới</label><input type="password" id="rp_conf" name="confirm_password" required minlength="8" maxlength="72" autocomplete="new-password"></div>
                        <button type="submit" class="btn-auth-submit">ĐỔI MẬT KHẨU</button>
                    </form>
                    <p class="auth-footer">Đổi xong, mọi thiết bị đang "ghi nhớ đăng nhập" sẽ phải đăng nhập lại.</p>
                <?php else: ?>
                    <?php http_response_code(400); ?>
                    <h1 class="auth-title">Liên kết không dùng được</h1>
                    <p class="auth-subtitle">Liên kết đặt lại mật khẩu không đúng, đã hết hạn (<?= PASSWORD_RESET_MINUTES ?> phút) hoặc đã được dùng.</p>
                    <a href="forgot.php" class="btn-auth-submit" style="display:block;text-align:center;text-decoration:none;">YÊU CẦU LIÊN KẾT MỚI</a>
                <?php endif; ?>
                <p class="auth-footer"><a href="login.php" class="auth-link">← Quay lại đăng nhập</a></p>
            </div>
        </div>
    </div>
</body>
</html>

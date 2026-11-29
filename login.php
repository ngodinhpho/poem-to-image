<?php
require 'auth.php';
require_once 'security.php';
require_once 'mailer.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';

// Bắt thông báo thành công từ trang Register chuyển qua
if (isset($_GET['success']) && $_GET['success'] == 1) {
    $success = "Đăng ký thành công! Vui lòng đăng nhập.";
}
if (isset($_GET['verified']) && $_GET['verified'] == 1) {
    $success = "Email đã được xác minh. Bạn có thể đăng nhập.";
}
if (isset($_GET['reset']) && $_GET['reset'] == 1) {
    $success = "Đã đặt lại mật khẩu. Hãy đăng nhập bằng mật khẩu mới.";
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die("Yêu cầu không hợp lệ, vui lòng tải lại trang (F5) và thử lại.");
    }

    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip  = client_ip();
    $key = attempt_key($username);

    // Đã sai quá nhiều lần → từ chối ngay, KHÔNG kiểm tra mật khẩu (để kẻ dò không biết đoán đúng hay sai).
    $wait = login_block_seconds($pdo, $ip, $key);
    if ($wait > 0) {
        $error = "Bạn đã nhập sai quá nhiều lần. Vui lòng thử lại sau " . wait_text($wait) . ".";
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR email = ?");
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            login_clear($pdo, $ip, $key);
            // Mật khẩu đúng nhưng email chưa xác minh → không cho vào, đưa tới trang gửi lại email xác minh.
            // (Chỉ tới bước này khi đã đúng mật khẩu, nên không để lộ tài khoản nào tồn tại.)
            if (email_verification_enabled() && (int)($user['email_verified'] ?? 1) === 0) {
                $_SESSION['verify_pending'] = ['uid' => (int)$user['id'], 'email' => (string)$user['email'], 'username' => (string)$user['username']];
                header("Location: verify_notice.php?r=login");
                exit();
            }
            session_regenerate_id(true);   // đổi mã phiên sau khi đăng nhập (chống session fixation)
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            if (!empty($_POST['remember'])) {
                remember_issue($pdo, (int)$user['id']);   // ô "Ghi nhớ đăng nhập": giữ đăng nhập 30 ngày
            }
            header("Location: create.php");
            exit();
        } else {
            login_fail($pdo, $ip, $key);
            $error = "Sai tên đăng nhập hoặc mật khẩu!";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Đăng Nhập</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="auth-layout">

    <?php render_nav(''); ?>

    <div class="auth-container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <h1 class="auth-title">Chào mừng trở lại</h1>
                <p class="auth-subtitle">Đăng nhập để tiếp tục sáng tạo nghệ thuật AI</p>

                <?php if($error): ?>
                    <div class="alert alert-error">
                        <svg style="width:20px;height:20px;margin-right:8px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        <?= $error ?>
                    </div>
                <?php endif; ?>

                <?php if($success && !$error): ?>
                    <div class="alert alert-success">
                        <svg style="width:20px;height:20px;margin-right:8px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        <?= $success ?>
                    </div>
                <?php endif; ?>

                <form action="login.php" method="POST" class="auth-form">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <div class="input-group">
                        <label for="username">Tên đăng nhập hoặc Email</label>
                        <input type="text" id="username" name="username" placeholder="Nhập tài khoản hoặc email..." required>
                    </div>

                    <div class="input-group">
                        <div class="label-wrapper">
                            <label for="password">Mật khẩu</label>
                            <a href="forgot.php" class="auth-link small">Quên mật khẩu?</a>
                        </div>
                        <div class="password-wrapper">
                            <input type="password" id="password" name="password" placeholder="••••••••" required>
                            <span class="toggle-password" onclick="togglePassword('password', 'eye-icon-login')">
                                <svg id="eye-icon-login" style="width: 20px; height: 20px;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                            </span>
                        </div>
                    </div>

                    <div class="auth-options" style="margin-top: 10px;">
                        <label class="checkbox-container">
                            <input type="checkbox" name="remember">
                            <span class="checkmark"></span>
                            Ghi nhớ đăng nhập
                        </label>
                    </div>

                    <button type="submit" class="btn-auth-submit">ĐĂNG NHẬP</button>
                </form>

                <p class="auth-footer">
                    Chưa có tài khoản? <a href="register.php" class="auth-link">Đăng ký ngay</a>
                </p>
            </div>
        </div>
    </div>

    <script>
        function togglePassword(inputId, iconId) {
            const input = document.getElementById(inputId);
            const icon = document.getElementById(iconId);
            if (input.type === "password") {
                input.type = "text";
                icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88" />';
            } else {
                input.type = "password";
                icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />';
            }
        }
    </script>
</body>
</html>
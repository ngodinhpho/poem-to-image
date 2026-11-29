<?php
require 'auth.php';
require_once 'security.php';
require_once 'mailer.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die("Yêu cầu không hợp lệ, vui lòng tải lại trang (F5) và thử lại.");
    }

    $username = trim((string)($_POST['username'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm_password = (string)($_POST['confirm_password'] ?? '');
    $ip = client_ip();

    $wait = register_block_seconds($pdo, $ip);
    if ($wait > 0) {
        $error = "Bạn đã đăng ký quá nhiều lần. Vui lòng thử lại sau " . wait_text($wait) . ".";
    } else {
        register_record($pdo, $ip);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $username)) {
            $error = "Tên đăng nhập gồm 3–30 ký tự: chữ không dấu, số, dấu gạch dưới, dấu chấm hoặc gạch ngang!";
        } elseif (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Email không hợp lệ!";
        } elseif (strlen($password) < 8) {
            $error = "Mật khẩu phải có ít nhất 8 ký tự!";
        } elseif (strlen($password) > 72) {
            $error = "Mật khẩu tối đa 72 ký tự!";   // giới hạn của bcrypt: phần dư bị bỏ qua âm thầm
        } elseif ($password !== $confirm_password) {
            $error = "Mật khẩu xác nhận không khớp!";
        } else {
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
            $need_verify = email_verification_enabled();
            try {
                if ($need_verify) {
                    // Dọn các đăng ký cũ chưa xác minh, và nhường chỗ cho người đăng ký sau nếu trùng tên/email với một
                    // tài khoản CHƯA xác minh (nếu không, ai đó có thể "chiếm" email của người khác bằng cách đăng ký trước).
                    purge_unverified_users($pdo);
                    $stale = $pdo->prepare("SELECT id FROM users WHERE email_verified = 0 AND (email = ? OR username = ?)");
                    $stale->execute([$email, $username]);
                    foreach ($stale->fetchAll(PDO::FETCH_COLUMN) as $old_id) {
                        $pdo->prepare("DELETE FROM email_tokens WHERE user_id = ?")->execute([(int)$old_id]);
                        $pdo->prepare("DELETE FROM users WHERE id = ? AND email_verified = 0")->execute([(int)$old_id]);
                    }
                    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, email_verified) VALUES (?, ?, ?, 0)");
                } else {
                    $stmt = $pdo->prepare("INSERT INTO users (username, email, password) VALUES (?, ?, ?)");
                }
                if ($stmt->execute([$username, $email, $hashed_password])) {
                    if ($need_verify) {
                        // Chưa cho đăng nhập: gửi email xác minh rồi chuyển sang trang hướng dẫn
                        $new_id = (int)$pdo->lastInsertId();
                        $_SESSION['verify_pending'] = ['uid' => $new_id, 'email' => $email, 'username' => $username];
                        $res = send_verification_email($pdo, $new_id, $email, $username);
                        header("Location: verify_notice.php?r=" . urlencode($res));
                        exit();
                    }
                    // Đăng ký thành công -> Chuyển về login kèm thông báo
                    header("Location: login.php?success=1");
                    exit();
                }
            } catch (PDOException $e) {
                if ($e->getCode() == '23000') {
                    $error = "Tên đăng nhập hoặc Email này đã được sử dụng!";
                } else {
                    $error = "Đã có lỗi xảy ra, vui lòng thử lại sau!";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Đăng Ký</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="auth-layout">

    <?php render_nav(''); ?>

    <div class="auth-container">
        <div class="auth-wrapper">
            <div class="auth-card">
                <h1 class="auth-title">Tạo tài khoản mới</h1>
                <p class="auth-subtitle">Khám phá và xây dựng không gian nghệ thuật của riêng bạn</p>

                <?php if($error): ?>
                    <div class="alert alert-error">
                        <svg style="width:20px;height:20px;margin-right:8px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        <?= $error ?>
                    </div>
                <?php endif; ?>

                <form action="" method="POST" class="auth-form" id="registerForm">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <div class="input-group">
                        <label for="username">Tên đăng nhập</label>
                        <input type="text" id="username" name="username" placeholder="Chỉ viết liền không dấu..." required>
                    </div>

                    <div class="input-group">
                        <label for="email">Địa chỉ Email</label>
                        <input type="email" id="email" name="email" placeholder="name@example.com" required>
                    </div>

                    <div class="input-group">
                        <label for="password">Mật khẩu</label>
                        <div class="password-wrapper">
                            <input type="password" id="password" name="password" placeholder="Tối thiểu 8 ký tự..." minlength="8" required>
                            <span class="toggle-password" onclick="togglePassword('password', 'eye-icon-1')">
                                <svg id="eye-icon-1" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                            </span>
                        </div>
                    </div>

                    <div class="input-group" id="confirm_group">
                        <label for="confirm_password">Xác nhận mật khẩu</label>
                        <div class="password-wrapper">
                            <input type="password" id="confirm_password" name="confirm_password" placeholder="Nhập lại mật khẩu..." required>
                            <span class="toggle-password" onclick="togglePassword('confirm_password', 'eye-icon-2')">
                                <svg id="eye-icon-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                            </span>
                        </div>
                        <div class="error-text" id="confirm_error">Vui lòng xác nhận mật khẩu cho đúng.</div>
                    </div>

                    <div class="auth-options" style="margin-top: 10px;">
                        <label class="checkbox-container">
                            <input type="checkbox" name="terms" required>
                            <span class="checkmark"></span>
                            Tôi đồng ý với <a href="terms.php" target="_blank" class="auth-link">Điều khoản dịch vụ</a>
                        </label>
                    </div>

                    <button type="submit" class="btn-auth-submit">ĐĂNG KÝ TÀI KHOẢN</button>
                </form>

                <p class="auth-footer">
                    Đã có tài khoản? <a href="login.php" class="auth-link">Đăng nhập</a>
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

        document.getElementById('registerForm').addEventListener('submit', function(e) {
            const pw = document.getElementById('password').value;
            const cpw = document.getElementById('confirm_password').value;
            const cpwGroup = document.getElementById('confirm_group');
            const errText = document.getElementById('confirm_error');

            if (pw !== cpw) {
                e.preventDefault(); 
                cpwGroup.classList.add('input-error');
                errText.style.display = 'block';
            } else {
                cpwGroup.classList.remove('input-error');
                errText.style.display = 'none';
            }
        });
    </script>
</body>
</html>
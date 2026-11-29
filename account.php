<?php
// Trang tài khoản: thông tin, thống kê cá nhân, đổi mật khẩu, xóa tài khoản.
ob_start();          // để gửi email báo "đã đổi mật khẩu" SAU khi trang đã trả lời xong (xem cuối file)
require 'auth.php';
require_once 'security.php';
require_once 'mailer.php';
require_once 'queue.php';
require_once 'catalog.php';
require_once 'social.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit(); }
$uid = (int)$_SESSION['user_id'];
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

$error = '';
$success = '';
$notify_pw = null;      // thông tin để gửi email báo đổi mật khẩu (nếu có)

// Lấy mật khẩu băm + tên của chính người dùng (luôn hỏi CSDL, không tin SESSION)
function load_user(PDO $pdo, int $uid): array {
    $st = $pdo->prepare("SELECT id, username, email, password FROM users WHERE id = ?");
    $st->execute([$uid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $u = load_user($pdo, $uid);

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Phiên làm việc không hợp lệ, vui lòng tải lại trang.';
    } elseif (!$u) {
        $error = 'Không tìm thấy tài khoản.';
    } else {
        $ip   = client_ip();
        $key  = attempt_key($u['username']);
        $wait = login_block_seconds($pdo, $ip, $key);     // dùng chung bộ đếm với đăng nhập: không thể dò mật khẩu qua trang này
        $current = (string)($_POST['current_password'] ?? '');

        if ($wait > 0) {
            $error = 'Bạn đã nhập sai quá nhiều lần. Vui lòng thử lại sau ' . wait_text($wait) . '.';
        } elseif (!password_verify($current, $u['password'])) {
            login_fail($pdo, $ip, $key);
            $error = 'Mật khẩu hiện tại không đúng!';
        } elseif ($action === 'change_password') {
            $new = (string)($_POST['new_password'] ?? '');
            $confirm = (string)($_POST['confirm_password'] ?? '');
            if (strlen($new) < 8)            $error = 'Mật khẩu mới phải có ít nhất 8 ký tự!';
            elseif (strlen($new) > 72)       $error = 'Mật khẩu mới tối đa 72 ký tự!';
            elseif ($new !== $confirm)       $error = 'Mật khẩu xác nhận không khớp!';
            elseif ($new === $current)       $error = 'Mật khẩu mới phải khác mật khẩu hiện tại!';
            else {
                // Đổi mật khẩu + xóa mọi mã đặt lại còn hạn (nếu không, liên kết cũ trong email vẫn đổi lại được mật khẩu)
                // + hủy "ghi nhớ đăng nhập" trên mọi thiết bị + mở khóa đăng nhập sai
                try {
                    set_new_password($pdo, $uid, (string)$u['username'], $new);
                    login_clear($pdo, $ip, $key);
                    remember_forget($pdo);          // xóa cookie "ghi nhớ" của thiết bị này
                    session_regenerate_id(true);
                    $notify_pw = ['email' => (string)$u['email'], 'username' => (string)$u['username'], 'ip' => $ip];
                    $success = 'Đã đổi mật khẩu. Các thiết bị đang "ghi nhớ đăng nhập" đã bị hủy.';
                } catch (Throwable $e) {
                    error_log('THOVIET change_password: ' . $e->getMessage());
                    $error = 'Không đổi được mật khẩu. Bạn đã import lại schema.sql (thêm bảng password_resets) chưa?';
                }
            }
        } elseif ($action === 'delete_account') {
            if (is_admin()) {
                $error = 'Tài khoản quản trị viên không thể tự xóa. Hãy bỏ quyền quản trị trước (UPDATE users SET is_admin = 0 ...).';
            } else {
                $st = $pdo->prepare("SELECT COUNT(*) FROM jobs WHERE user_id = ? AND status IN ('queued','running')");
                $st->execute([$uid]);
                if ((int)$st->fetchColumn() > 0) {
                    $error = 'Bạn đang có ảnh đang được tạo. Hãy chờ xong hoặc hủy yêu cầu trước khi xóa tài khoản.';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $st = $pdo->prepare("SELECT image_url FROM images WHERE user_id = ?");
                        $st->execute([$uid]);
                        $files = $st->fetchAll(PDO::FETCH_COLUMN);
                        $st = $pdo->prepare("SELECT id FROM images WHERE user_id = ?");
                        $st->execute([$uid]);
                        purge_image_social($pdo, $st->fetchAll(PDO::FETCH_COLUMN));         // phiếu/báo cáo trên ảnh của họ
                        // phiếu bình chọn, báo cáo họ đã gửi, mã xác minh email, nhật ký kiểm duyệt
                        $pdo->prepare("DELETE FROM image_votes WHERE user_id = ?")->execute([$uid]);
                        $pdo->prepare("DELETE FROM image_reports WHERE reporter_id = ?")->execute([$uid]);
                        $pdo->prepare("DELETE FROM email_tokens WHERE user_id = ?")->execute([$uid]);
                        $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$uid]);
                        $pdo->prepare("DELETE FROM moderation_log WHERE user_id = ?")->execute([$uid]);
                        foreach (['images', 'jobs', 'remember_tokens'] as $tbl) {
                            $pdo->prepare("DELETE FROM $tbl WHERE user_id = ?")->execute([$uid]);
                        }
                        $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$key]);
                        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
                        $pdo->commit();
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        error_log('THOVIET delete_account: ' . $e->getMessage());
                        $files = null;
                        $error = 'Không xóa được tài khoản, vui lòng thử lại sau.';
                    }
                    if (is_array($files)) {
                        foreach ($files as $f) remove_image_file((string)$f);   // xóa file sau khi CSDL đã xóa xong
                        remember_forget($pdo);
                        session_unset();
                        session_destroy();
                        header('Location: index.php');
                        exit();
                    }
                }
            }
        }
    }
}

// ---- Dữ liệu hiển thị ----
$info = load_user($pdo, $uid);
$joined = null;
try {
    $st = $pdo->prepare("SELECT created_at FROM users WHERE id = ?");
    $st->execute([$uid]);
    $joined = $st->fetchColumn() ?: null;
} catch (Throwable $e) {}

$stats = ['n' => 0, 'fav' => 0, 'up' => 0, 'down' => 0, 'shared' => 0];
try {
    $st = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(is_favorite = 1), 0) AS fav, COALESCE(SUM(rating = 1), 0) AS up,
                                COALESCE(SUM(rating = -1), 0) AS down, COALESCE(SUM(share_token IS NOT NULL), 0) AS shared
                           FROM images WHERE user_id = ?");
    $st->execute([$uid]);
    $stats = $st->fetch(PDO::FETCH_ASSOC) ?: $stats;
} catch (Throwable $e) {
    error_log('THOVIET account stats: ' . $e->getMessage());
}
$top_style = null;
try {
    $st = $pdo->prepare("SELECT genre FROM images WHERE user_id = ? AND genre IS NOT NULL GROUP BY genre ORDER BY COUNT(*) DESC LIMIT 1");
    $st->execute([$uid]);
    $g = (string)$st->fetchColumn();
    $top_style = genre_labels()[$g] ?? null;
} catch (Throwable $e) {}
$limit = daily_limit();
$used  = used_today($pdo, $uid);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Tài khoản</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="main-layout">

    <?php render_nav('account'); ?>

    <main class="page-wrapper">
        <div class="page-head">
            <div>
                <h1>Tài khoản của tôi</h1>
                <p>Thông tin, thống kê cá nhân và bảo mật tài khoản</p>
            </div>
        </div>

        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>

        <div class="panel-section">
            <h2>Thông tin</h2>
            <div class="kv">
                <div><span class="k">Tên đăng nhập</span><?= htmlspecialchars((string)($info['username'] ?? '')) ?></div>
                <div><span class="k">Email</span><?= htmlspecialchars((string)($info['email'] ?? '')) ?></div>
                <?php if ($joined): ?><div><span class="k">Tham gia</span><?= date('d/m/Y', strtotime((string)$joined)) ?></div><?php endif; ?>
                <div><span class="k">Vai trò</span><?= is_admin() ? 'Quản trị viên' : 'Thành viên' ?></div>
            </div>
        </div>

        <div class="stat-cards">
            <div class="stat-card"><div class="label">Ảnh đã tạo</div><div class="value"><?= (int)$stats['n'] ?></div>
                <div class="sub"><?= $top_style ? 'Hay dùng nhất: ' . htmlspecialchars($top_style) : 'Chưa có ảnh nào' ?></div></div>
            <div class="stat-card"><div class="label">Ảnh yêu thích</div><div class="value"><?= (int)$stats['fav'] ?></div>
                <div class="sub">đã thả tim</div></div>
            <div class="stat-card"><div class="label">Bạn đã đánh giá</div><div class="value"><?= (int)$stats['up'] + (int)$stats['down'] ?></div>
                <div class="sub">Thích <?= (int)$stats['up'] ?> · Không thích <?= (int)$stats['down'] ?></div></div>
            <div class="stat-card"><div class="label">Đang chia sẻ</div><div class="value"><?= (int)$stats['shared'] ?></div>
                <div class="sub">ảnh có liên kết công khai</div></div>
            <div class="stat-card"><div class="label">Hôm nay</div>
                <div class="value"><?= $limit > 0 ? $used . '/' . $limit : $used ?></div>
                <div class="sub"><?= $limit > 0 ? 'lượt tạo ảnh đã dùng' : 'ảnh đã tạo (không giới hạn)' ?></div></div>
        </div>

        <div class="two-col">
            <div class="panel-section">
                <h2>Đổi mật khẩu</h2>
                <form method="post" action="account.php" class="auth-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <div class="input-group"><label for="cp_cur">Mật khẩu hiện tại</label><input type="password" id="cp_cur" name="current_password" required autocomplete="current-password"></div>
                    <div class="input-group"><label for="cp_new">Mật khẩu mới (8–72 ký tự)</label><input type="password" id="cp_new" name="new_password" required minlength="8" maxlength="72" autocomplete="new-password"></div>
                    <div class="input-group"><label for="cp_conf">Nhập lại mật khẩu mới</label><input type="password" id="cp_conf" name="confirm_password" required minlength="8" maxlength="72" autocomplete="new-password"></div>
                    <button type="submit" class="btn-auth-submit">ĐỔI MẬT KHẨU</button>
                </form>
            </div>

            <div class="panel-section danger-zone">
                <h2>Xóa tài khoản</h2>
                <p class="muted">Xóa vĩnh viễn tài khoản cùng <strong>toàn bộ ảnh</strong>, lịch sử tạo ảnh và các liên kết chia sẻ của bạn. Không thể khôi phục.</p>
                <form method="post" action="account.php" class="auth-form" onsubmit="return confirm('Bạn chắc chắn muốn XÓA VĨNH VIỄN tài khoản và toàn bộ ảnh?');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="delete_account">
                    <div class="input-group"><label for="del_pw">Nhập mật khẩu để xác nhận</label><input type="password" id="del_pw" name="current_password" required autocomplete="current-password"></div>
                    <button type="submit" class="btn-danger">XÓA TÀI KHOẢN</button>
                </form>
            </div>
        </div>
    </main>
</body>
</html>
<?php
// Email báo "mật khẩu vừa được đổi" — gửi sau khi đã trả lời trình duyệt (SMTP chậm cũng không làm trang đứng).
if ($notify_pw !== null) {
    finish_response_early();
    send_password_changed_notice($notify_pw['email'], $notify_pw['username'], $notify_pw['ip'], 'đổi trong trang Tài khoản');
}

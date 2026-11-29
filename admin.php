<?php
// Trang thống kê dành cho quản trị viên. Cấp quyền bằng SQL:  UPDATE users SET is_admin = 1 WHERE username = 'ten_cua_ban';
require 'auth.php';
require_once 'queue.php';
require_once 'catalog.php';
require_once 'security.php';
require_once 'social.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit(); }
if (!is_admin()) {
    http_response_code(403);
    die('Bạn không có quyền truy cập trang này. <a href="index.php">Về trang chủ</a>');
}

if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

// ---- Đặt lại mật khẩu giúp người dùng (thay cho "quên mật khẩu" vì chưa có máy chủ gửi email) ----
// Mật khẩu tạm chỉ hiện MỘT lần cho quản trị viên (qua session + chuyển hướng), không lưu ở đâu khác.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_password'
    && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
    $target = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $st = $pdo->prepare("SELECT id, username FROM users WHERE id = ?");
    $st->execute([$target ?: 0]);
    if ($u = $st->fetch(PDO::FETCH_ASSOC)) {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';   // bỏ ký tự dễ nhầm: 0 O 1 l I
        $temp = '';
        for ($i = 0; $i < 12; $i++) { $temp .= $alphabet[random_int(0, strlen($alphabet) - 1)]; }
        $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($temp, PASSWORD_DEFAULT), $u['id']]);
        try { $pdo->prepare("DELETE FROM remember_tokens WHERE user_id = ?")->execute([$u['id']]); } catch (Throwable $e) {}
        try { $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([attempt_key($u['username'])]); } catch (Throwable $e) {}   // mở khóa nếu đang bị khóa
        $_SESSION['flash_reset'] = ['u' => $u['username'], 'p' => $temp];
    }
    header('Location: admin.php#users');
    exit();
}
$flash_reset = $_SESSION['flash_reset'] ?? null;
unset($_SESSION['flash_reset']);

// ---- Xác minh email thủ công & xử lý báo cáo vi phạm ----
// Mỗi hành động: kiểm tra CSRF → làm → ghi một dòng thông báo (flash) → chuyển hướng (tránh gửi lại form khi tải lại trang).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['verify_user', 'report_dismiss', 'report_hide', 'report_delete'], true)
    && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
    $act = (string)$_POST['action'];
    $flash = null; $anchor = '';
    try {
        if ($act === 'verify_user') {
            $uid_t = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $pdo->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$uid_t]);
            $flash = 'Đã xác minh email thủ công cho người dùng #' . $uid_t . '.'; $anchor = '#users';
        } else {
            $img_id = filter_var($_POST['image_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $anchor = '#reports';
            $st = $pdo->prepare("SELECT image_url FROM images WHERE id = ?");
            $st->execute([$img_id]);
            $img_row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$img_row) {
                $flash = 'Ảnh không còn tồn tại.';
            } elseif ($act === 'report_dismiss') {
                // Báo nhầm: đóng báo cáo, và nếu ảnh bị tự gỡ chỉ vì báo cáo thì mở khóa (chủ ảnh tự bật chia sẻ lại nếu muốn)
                $pdo->prepare("UPDATE image_reports SET status = 'dismissed', handled_at = NOW() WHERE image_id = ? AND status = 'open'")->execute([$img_id]);
                $pdo->prepare("UPDATE images SET hidden_at = NULL, hidden_reason = NULL WHERE id = ?")->execute([$img_id]);
                $flash = 'Đã bỏ qua báo cáo ảnh #' . $img_id . '.';
            } elseif ($act === 'report_hide') {
                $pdo->prepare("UPDATE image_reports SET status = 'upheld', handled_at = NOW() WHERE image_id = ? AND status = 'open'")->execute([$img_id]);
                $pdo->prepare("UPDATE images SET is_public = 0, share_token = NULL, hidden_at = COALESCE(hidden_at, NOW()), hidden_reason = ? WHERE id = ?")
                    ->execute(['Quản trị viên đã gỡ ảnh khỏi Cộng đồng vì vi phạm chính sách.', $img_id]);
                $flash = 'Đã gỡ ảnh #' . $img_id . ' khỏi Cộng đồng (chủ ảnh vẫn giữ ảnh trong Thư viện).';
            } else {   // report_delete
                $pdo->beginTransaction();
                purge_image_social($pdo, [$img_id]);
                $pdo->prepare("DELETE FROM images WHERE id = ?")->execute([$img_id]);
                $pdo->commit();
                remove_image_file((string)$img_row['image_url']);
                $flash = 'Đã xóa hẳn ảnh #' . $img_id . '.';
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('THOVIET admin action: ' . $e->getMessage());
        $flash = 'Có lỗi khi thực hiện thao tác. Xem log PHP.';
    }
    $_SESSION['flash_admin'] = $flash;
    header('Location: admin.php' . $anchor);
    exit();
}
$flash_admin = $_SESSION['flash_admin'] ?? null;
unset($_SESSION['flash_admin']);

$errors = [];
function qall(PDO $pdo, string $sql, array $params = []): array {
    global $errors;
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('THOVIET admin: ' . $e->getMessage());
        $errors['db'] = 'Không đọc được một phần dữ liệu. Bạn đã import lại schema.sql (thêm bảng jobs, cột clip_poem...) chưa?';
        return [];
    }
}
function qone(PDO $pdo, string $sql, array $params = []): array { return qall($pdo, $sql, $params)[0] ?? []; }
function n($v, int $dec = 0): string { return $v === null || $v === '' ? '—' : number_format((float)$v, $dec, ',', '.'); }
function pct($num, $den): string { return ($den > 0) ? number_format(100 * $num / $den, 1, ',', '.') . '%' : '—'; }

$CANCEL = 'Bạn đã hủy yêu cầu.';   // người dùng tự hủy không tính là lỗi hệ thống

$tot = qone($pdo, "SELECT (SELECT COUNT(*) FROM users) AS users, (SELECT COUNT(*) FROM images) AS images,
                          (SELECT COUNT(*) FROM images WHERE created_at >= CURDATE()) AS images_today,
                          (SELECT COUNT(*) FROM jobs WHERE created_at >= CURDATE()) AS jobs_today");
$perf  = qone($pdo, "SELECT AVG(gen_seconds) AS avg_gen FROM images WHERE created_at >= NOW() - INTERVAL 30 DAY");
$jobs7 = qone($pdo, "SELECT COALESCE(SUM(status = 'done'), 0) AS ok,
                            COALESCE(SUM(status = 'error' AND mod_flag IS NULL AND (error_message IS NULL OR error_message <> ?)), 0) AS fail,
                            AVG(CASE WHEN status = 'done' THEN TIMESTAMPDIFF(SECOND, created_at, started_at) END) AS avg_wait
                       FROM jobs WHERE created_at >= NOW() - INTERVAL 7 DAY", [$CANCEL]);
$rate  = qone($pdo, "SELECT COALESCE(SUM(rating = 1), 0) AS up, COALESCE(SUM(rating = -1), 0) AS down,
                            COALESCE(SUM(is_favorite = 1), 0) AS fav, COUNT(*) AS total, COUNT(clip_poem) AS n_clip, AVG(clip_poem) AS avg_clip
                       FROM images");

// Số ảnh 14 ngày gần nhất (kể cả ngày không có ảnh nào)
$today_db = qone($pdo, "SELECT CURDATE() AS d")['d'] ?? date('Y-m-d');
$per_day  = [];
foreach (qall($pdo, "SELECT DATE(created_at) AS d, COUNT(*) AS c FROM images WHERE created_at >= CURDATE() - INTERVAL 13 DAY GROUP BY DATE(created_at)") as $r) {
    $per_day[$r['d']] = (int)$r['c'];
}
$days = [];
$base = new DateTime($today_db);
for ($i = 13; $i >= 0; $i--) {
    $d = (clone $base)->modify("-$i day")->format('Y-m-d');
    $days[$d] = $per_day[$d] ?? 0;
}
$max_day = max(1, max($days));

$GENRES = genre_labels() + ['' => '(chưa có — ảnh bản cũ)'];
$by_genre = qall($pdo, "SELECT COALESCE(genre, '') AS g, COUNT(*) AS n, COALESCE(SUM(rating = 1), 0) AS up, COALESCE(SUM(rating = -1), 0) AS down,
                               AVG(clip_poem) AS clip, AVG(gen_seconds) AS secs
                          FROM images GROUP BY COALESCE(genre, '') ORDER BY n DESC");

$worker = qone($pdo, "SELECT TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age, info FROM worker_status WHERE id = 1");
$queue  = qone($pdo, "SELECT COALESCE(SUM(status = 'queued'), 0) AS q, COALESCE(SUM(status = 'running'), 0) AS r FROM jobs WHERE status IN ('queued','running')");
$w_alive = isset($worker['age']) && $worker['age'] !== null && (int)$worker['age'] < WORKER_ALIVE_SEC;
$w_info  = (isset($worker['info']) && $worker['info']) ? (json_decode($worker['info'], true) ?: []) : [];

$fails = qall($pdo, "SELECT j.id, j.created_at, u.username, j.poem, j.error_message
                       FROM jobs j LEFT JOIN users u ON u.id = j.user_id
                      WHERE j.status = 'error' AND j.mod_flag IS NULL AND (j.error_message IS NULL OR j.error_message <> ?)
                      ORDER BY j.id DESC LIMIT 15", [$CANCEL]);

$users = qall($pdo, "SELECT u.id, u.username, u.email, u.is_admin, u.created_at, u.email_verified,
                            (SELECT COUNT(*) FROM images i WHERE i.user_id = u.id) AS n
                       FROM users u ORDER BY u.id DESC LIMIT 100");

// Báo cáo đang chờ xử lý, gom theo ảnh
$reports = qall($pdo, "SELECT i.id, i.image_url, i.prompt, i.hidden_at, i.is_public, u.username AS owner,
                              COUNT(r.id) AS n, GROUP_CONCAT(DISTINCT r.reason) AS reasons, MAX(r.created_at) AS last_at
                         FROM image_reports r JOIN images i ON i.id = r.image_id LEFT JOIN users u ON u.id = i.user_id
                        WHERE r.status = 'open'
                        GROUP BY i.id, i.image_url, i.prompt, i.hidden_at, i.is_public, u.username
                        ORDER BY n DESC, last_at DESC LIMIT 30");
$report_notes = [];
if ($reports) {
    $ids = implode(',', array_map(fn($r) => (int)$r['id'], $reports));
    foreach (qall($pdo, "SELECT image_id, note FROM image_reports WHERE status = 'open' AND note IS NOT NULL AND image_id IN ($ids) ORDER BY id DESC") as $nr) {
        $report_notes[(int)$nr['image_id']][] = (string)$nr['note'];
    }
}
$mod_counts = qall($pdo, "SELECT source, category, COUNT(*) AS n FROM moderation_log WHERE created_at >= NOW() - INTERVAL 7 DAY GROUP BY source, category ORDER BY n DESC");
$mod_users  = qall($pdo, "SELECT u.username, COUNT(*) AS n FROM moderation_log m LEFT JOIN users u ON u.id = m.user_id
                           WHERE m.created_at >= NOW() - INTERVAL 7 DAY GROUP BY m.user_id, u.username ORDER BY n DESC LIMIT 5");
$mod_recent = qall($pdo, "SELECT m.created_at, m.source, m.category, m.excerpt, u.username FROM moderation_log m
                            LEFT JOIN users u ON u.id = m.user_id ORDER BY m.id DESC LIMIT 15");
$mod_total  = array_sum(array_map(fn($r) => (int)$r['n'], $mod_counts));

$rated = (int)($rate['up'] ?? 0) + (int)($rate['down'] ?? 0);
$jobs_finished = (int)($jobs7['ok'] ?? 0) + (int)($jobs7['fail'] ?? 0);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Thống Kê</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <style>
        .admin-wrapper { padding: 30px 40px 50px; max-width: 1400px; margin: 0 auto; width: 100%; height: calc(100vh - 75px); overflow-y: auto; }
        .admin-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 20px; margin-bottom: 24px; flex-wrap: wrap; }
        .admin-head h1 { color: var(--text-main); font-size: 24px; font-weight: 700; text-transform: uppercase; letter-spacing: 1.5px; }
        .admin-head p { color: var(--text-muted); font-size: 15px; }
        .admin-btn {
            padding: 9px 20px; border-radius: 20px; background-color: var(--primary-blue); color: white; text-decoration: none;
            font-size: 14px; font-weight: 500; transition: 0.2s;
        }
        .admin-btn:hover { background-color: var(--primary-hover); }
        .admin-note { background-color: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 10px; padding: 12px 16px; color: #b3452a; margin-bottom: 20px; font-size: 14px; }


        .admin-section { background-color: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px; padding: 20px 22px; margin-bottom: 24px; }
        .admin-section h2 { color: var(--text-main); font-size: 14px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 14px; }
        .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
        @media (max-width: 1000px) { .two-col { grid-template-columns: 1fr; } }

        .status-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 8px; background-color: var(--text-muted); }
        .status-dot.on { background-color: var(--primary-blue); }
        .status-dot.off { background-color: #b3452a; }
        .kv { color: var(--text-main); font-size: 14px; line-height: 1.8; }
        .kv span.k { color: var(--text-muted); display: inline-block; min-width: 130px; }

        .bar-row { display: grid; grid-template-columns: 70px 1fr 44px; gap: 10px; align-items: center; margin-bottom: 6px; font-size: 13px; color: var(--text-main); }
        .bar-track { height: 10px; background-color: var(--bg-main); border-radius: 5px; overflow: hidden; }
        .bar-fill { height: 100%; background-color: var(--primary-blue); border-radius: 5px; }
        .bar-row .num { text-align: right; color: var(--text-muted); }

        table.admin-table { width: 100%; border-collapse: collapse; font-size: 14px; color: var(--text-main); }
        .admin-table th { text-align: left; color: var(--text-muted); font-weight: 600; font-size: 13px; padding: 8px 10px; border-bottom: 1px solid var(--border-color); }
        .admin-table td { padding: 9px 10px; border-bottom: 1px solid var(--border-color); vertical-align: top; }
        .admin-table tr:last-child td { border-bottom: none; }
        .admin-table td.num, .admin-table th.num { text-align: center; white-space: nowrap; }
        .table-scroll { overflow-x: auto; }
        .admin-note.ok { color: var(--text-main); border-color: var(--primary-blue); }
        .temp-pass { font-family: ui-monospace, Consolas, monospace; font-size: 18px; font-weight: 700; background-color: var(--bg-input);
            border: 1px dashed var(--primary-blue); border-radius: 8px; padding: 4px 12px; margin: 0 6px; user-select: all; }
        .reset-btn { padding: 5px 12px; border: 1px solid var(--border-color); border-radius: 14px; background: var(--bg-panel);
            color: var(--text-muted); font-size: 13px; font-family: inherit; cursor: pointer; transition: 0.2s; }
        .reset-btn:hover { border-color: #b3452a; color: #b3452a; }
        @media (max-width: 1000px) { .admin-wrapper { height: auto; overflow: visible; padding: 22px 16px 40px; } }
        @media (max-width: 600px) { .admin-head h1 { font-size: 20px; } .bar-row { grid-template-columns: 52px 1fr 36px; } }
        .report-row { display: grid; grid-template-columns: 120px 1fr auto; gap: 16px; padding: 14px 0; border-bottom: 1px solid var(--border-color); align-items: start; }
        .report-row:last-child { border-bottom: none; }
        .report-row img { width: 120px; aspect-ratio: 3 / 2; object-fit: cover; border-radius: 8px; border: 1px solid var(--border-color); display: block; }
        .report-info { font-size: 14px; color: var(--text-main); line-height: 1.6; min-width: 0; }
        .report-info .poem { font-weight: 600; overflow-wrap: anywhere; }
        .report-info ul { margin: 6px 0 0 18px; color: var(--text-muted); font-size: 13px; }
        .report-btns { display: flex; flex-direction: column; gap: 6px; }
        .report-btns form { margin: 0; }
        .report-btns button { width: 100%; white-space: nowrap; }
        .reset-btn.danger:hover { border-color: #b3452a; color: #b3452a; }
        .tag { display: inline-block; padding: 1px 9px; border: 1px solid var(--border-color); border-radius: 10px; font-size: 12px; color: var(--text-muted); margin-right: 4px; }
        .tag.warn { border-color: #b3452a; color: #b3452a; }
        @media (max-width: 700px) { .report-row { grid-template-columns: 90px 1fr; } .report-row img { width: 90px; } .report-btns { grid-column: 1 / -1; flex-direction: row; flex-wrap: wrap; } .report-btns form { flex: 1; } }
        .muted { color: var(--text-muted); }
        .hint { color: var(--text-muted); font-size: 13px; margin-top: 12px; }
    </style>
</head>
<body class="main-layout">

    <?php render_nav('admin'); ?>

    <main class="admin-wrapper">
        <div class="admin-head">
            <div>
                <h1>Thống kê hệ thống</h1>
                <p>Số liệu để theo dõi vận hành và đánh giá chất lượng ảnh</p>
            </div>
            <a class="admin-btn" href="admin_export.php">Tải dữ liệu đánh giá (CSV)</a>
        </div>

        <?php foreach ($errors as $e): ?><div class="admin-note"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>
        <?php if ($flash_admin): ?><div class="admin-note ok"><?= htmlspecialchars($flash_admin) ?></div><?php endif; ?>
        <?php if ($flash_reset): ?>
            <div class="admin-note ok">Mật khẩu tạm của <strong><?= htmlspecialchars($flash_reset['u']) ?></strong>:
                <span class="temp-pass"><?= htmlspecialchars($flash_reset['p']) ?></span><br>
                <span class="muted">Chỉ hiện một lần. Hãy gửi riêng cho người dùng và nhắc họ vào <em>Tài khoản → Đổi mật khẩu</em> ngay sau khi đăng nhập.</span></div>
        <?php endif; ?>

        <div class="admin-section">
            <h2>AI server</h2>
            <div class="two-col">
                <div class="kv">
                    <div><span class="status-dot <?= $w_alive ? 'on' : 'off' ?>"></span><strong><?= $w_alive ? 'Đang chạy' : 'Đã tắt' ?></strong>
                        <?php if (isset($worker['age']) && $worker['age'] !== null): ?>
                            <span class="muted">— nhịp tim cuối cách đây <?= $w_alive ? (int)$worker['age'] . ' giây' : 'hơn ' . max(1, intdiv((int)$worker['age'], 60)) . ' phút' ?></span>
                        <?php else: ?><span class="muted">— chưa từng chạy</span><?php endif; ?>
                    </div>
                    <div><span class="k">Hàng đợi</span><?= (int)($queue['q'] ?? 0) ?> đang chờ · <?= (int)($queue['r'] ?? 0) ?> đang vẽ</div>
                </div>
                <div class="kv">
                    <?php if ($w_info): ?>
                        <div><span class="k">Thiết bị</span><?= htmlspecialchars((string)($w_info['gpu'] ?? $w_info['device'] ?? '—')) ?><?= isset($w_info['vram_total_gb']) ? ' · ' . htmlspecialchars((string)$w_info['vram_total_gb']) . ' GB' : '' ?></div>
                        <div><span class="k">Model</span><?= htmlspecialchars((string)($w_info['model'] ?? '—')) ?><?php $dt = (string)($w_info['unet_dtype'] ?? ''); if ($dt !== '' && $dt !== '?') echo ' · ' . htmlspecialchars($dt); ?></div>
                        <div><span class="k">Cấu hình</span><?= htmlspecialchars((string)($w_info['size'] ?? '')) ?> · <?= (int)($w_info['steps'] ?? 0) ?> bước · CLIP <?= !empty($w_info['clip']) ? 'bật' : 'tắt' ?></div>
                    <?php else: ?><div class="muted">Chưa có thông tin — hãy chạy ai_server.py.</div><?php endif; ?>
                </div>
            </div>
        </div>

        <div class="stat-cards cols-4">
            <div class="stat-card"><div class="label">Người dùng</div><div class="value"><?= n($tot['users'] ?? null) ?></div>
                <div class="sub">tài khoản đã đăng ký</div></div>
            <div class="stat-card"><div class="label">Tổng số ảnh</div><div class="value"><?= n($tot['images'] ?? null) ?></div>
                <div class="sub">Hôm nay: <?= n($tot['images_today'] ?? null) ?> ảnh · <?= n($tot['jobs_today'] ?? null) ?> yêu cầu</div></div>
            <div class="stat-card"><div class="label">Tỉ lệ lỗi (7 ngày)</div><div class="value"><?= pct($jobs7['fail'] ?? 0, $jobs_finished) ?></div>
                <div class="sub"><?= (int)($jobs7['fail'] ?? 0) ?> lỗi / <?= $jobs_finished ?> yêu cầu đã kết thúc</div></div>
            <div class="stat-card"><div class="label">Thời gian tạo ảnh</div><div class="value"><?= n($perf['avg_gen'] ?? null, 1) ?><?= isset($perf['avg_gen']) && $perf['avg_gen'] !== null ? ' s' : '' ?></div>
                <div class="sub">trung bình 30 ngày gần nhất</div></div>
            <div class="stat-card"><div class="label">Thời gian chờ hàng đợi</div><div class="value"><?= n($jobs7['avg_wait'] ?? null, 1) ?><?= isset($jobs7['avg_wait']) && $jobs7['avg_wait'] !== null ? ' s' : '' ?></div>
                <div class="sub">trung bình 7 ngày gần nhất</div></div>
            <div class="stat-card"><div class="label">Mức hài lòng</div><div class="value"><?= pct($rate['up'] ?? 0, $rated) ?></div>
                <div class="sub">Thích <?= (int)($rate['up'] ?? 0) ?> · Không thích <?= (int)($rate['down'] ?? 0) ?> · đã chấm <?= pct($rated, $rate['total'] ?? 0) ?> số ảnh</div></div>
            <div class="stat-card"><div class="label">Ảnh yêu thích</div><div class="value"><?= n($rate['fav'] ?? null) ?></div>
                <div class="sub"><?= pct($rate['fav'] ?? 0, $rate['total'] ?? 0) ?> tổng số ảnh</div></div>
            <div class="stat-card"><div class="label">Điểm CLIP thơ–ảnh</div><div class="value"><?= n($rate['avg_clip'] ?? null, 3) ?></div>
                <div class="sub">đã chấm <?= (int)($rate['n_clip'] ?? 0) ?> ảnh · chỉ so sánh tương đối</div></div>
        </div>

        <div class="two-col">
            <div class="admin-section">
                <h2>Số ảnh 14 ngày gần nhất</h2>
                <?php foreach ($days as $d => $c): ?>
                    <div class="bar-row">
                        <span><?= date('d/m', strtotime($d)) ?></span>
                        <div class="bar-track"><div class="bar-fill" style="width: <?= round(100 * $c / $max_day, 1) ?>%;"></div></div>
                        <span class="num"><?= $c ?></span>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="admin-section">
                <h2>Theo thể loại</h2>
                <div class="table-scroll">
                <table class="admin-table">
                    <thead><tr><th>Thể loại</th><th class="num">Ảnh</th><th class="num">Hài lòng</th><th class="num">CLIP</th><th class="num">Giây TB</th></tr></thead>
                    <tbody>
                    <?php foreach ($by_genre as $g): ?>
                        <tr>
                            <td><?= htmlspecialchars($GENRES[$g['g']] ?? $g['g']) ?></td>
                            <td class="num"><?= (int)$g['n'] ?></td>
                            <td class="num" title="Thích <?= (int)$g['up'] ?> · Không thích <?= (int)$g['down'] ?>"><?= pct($g['up'], (int)$g['up'] + (int)$g['down']) ?></td>
                            <td class="num"><?= n($g['clip'], 3) ?></td>
                            <td class="num"><?= n($g['secs'], 1) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$by_genre): ?><tr><td colspan="5" class="muted">Chưa có dữ liệu.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
                <p class="hint">Thể loại nào có mức hài lòng thấp là chỗ cần cải tiến prompt/style trước.</p>
            </div>
        </div>

        <div class="admin-section" id="reports">
            <h2>Báo cáo vi phạm đang chờ xử lý (<?= count($reports) ?>)</h2>
            <?php foreach ($reports as $rp): $reasons = array_filter(explode(',', (string)$rp['reasons'])); ?>
                <div class="report-row">
                    <a href="<?= htmlspecialchars(image_public_url((string)$rp['image_url'])) ?>" target="_blank" rel="noopener"><img src="<?= htmlspecialchars(image_public_url((string)$rp['image_url'])) ?>" alt="Ảnh bị báo cáo" loading="lazy"></a>
                    <div class="report-info">
                        <div class="poem"><?= htmlspecialchars(mb_strimwidth(str_replace("\n", ' / ', (string)$rp['prompt']), 0, 140, '…', 'UTF-8')) ?></div>
                        <div class="muted">Ảnh #<?= (int)$rp['id'] ?> · chủ ảnh: <?= htmlspecialchars((string)($rp['owner'] ?? '—')) ?> · <strong><?= (int)$rp['n'] ?></strong> báo cáo · gần nhất <?= date('d/m H:i', strtotime((string)$rp['last_at'])) ?>
                            <?php if ($rp['hidden_at']): ?> · <span class="tag warn">đang bị gỡ khỏi Cộng đồng</span><?php endif; ?></div>
                        <div style="margin-top:4px">
                            <?php foreach ($reasons as $rs): ?><span class="tag"><?= htmlspecialchars(REPORT_REASONS[$rs] ?? $rs) ?></span><?php endforeach; ?>
                        </div>
                        <?php if (!empty($report_notes[(int)$rp['id']])): ?>
                            <ul><?php foreach (array_slice($report_notes[(int)$rp['id']], 0, 3) as $note): ?><li><?= htmlspecialchars($note) ?></li><?php endforeach; ?></ul>
                        <?php endif; ?>
                    </div>
                    <div class="report-btns">
                        <?php foreach ([['report_hide', 'Gỡ khỏi Cộng đồng', '', 'Gỡ ảnh này khỏi Cộng đồng? Chủ ảnh vẫn giữ ảnh trong Thư viện.'],
                                        ['report_delete', 'Xóa ảnh', ' danger', 'Xóa HẲN ảnh này (cả file)? Không thể hoàn tác.'],
                                        ['report_dismiss', 'Bỏ qua (báo nhầm)', '', 'Đóng báo cáo và giữ ảnh?']] as [$a, $label, $cls, $ask]): ?>
                            <form method="post" action="admin.php" onsubmit="return confirm('<?= htmlspecialchars($ask, ENT_QUOTES) ?>');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="<?= $a ?>">
                                <input type="hidden" name="image_id" value="<?= (int)$rp['id'] ?>">
                                <button type="submit" class="reset-btn<?= $cls ?>"><?= $label ?></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if (!$reports): ?><p class="muted">Không có báo cáo nào đang chờ.</p><?php endif; ?>
            <p class="hint">Ảnh nhận đủ <?= report_autohide_threshold() ?: '∞' ?> báo cáo từ những người khác nhau sẽ tự bị gỡ khỏi Cộng đồng trong lúc chờ bạn quyết định (đổi bằng REPORT_AUTOHIDE trong .env; 0 = không tự gỡ).</p>
        </div>

        <div class="admin-section" id="moderation">
            <h2>Kiểm duyệt nội dung (7 ngày gần nhất)</h2>
            <div class="two-col">
                <div>
                    <p class="kv"><strong><?= $mod_total ?></strong> lượt bị chặn
                        <?php foreach ($mod_counts as $mc): ?>
                            <br><span class="muted"><?= $mc['source'] === 'gemini' ? 'Thơ (Gemini)' : 'Ảnh (bộ lọc an toàn)' ?> · <?= htmlspecialchars(MOD_LABELS[$mc['category']] ?? $mc['category']) ?>:</span> <?= (int)$mc['n'] ?>
                        <?php endforeach; ?></p>
                    <?php if ($mod_users): ?>
                        <p class="kv" style="margin-top:10px"><span class="muted">Hay bị chặn nhất:</span>
                            <?php foreach ($mod_users as $mu): ?><br><?= htmlspecialchars((string)($mu['username'] ?? '(đã xóa)')) ?> — <?= (int)$mu['n'] ?> lần<?php endforeach; ?></p>
                    <?php endif; ?>
                </div>
                <p class="hint" style="margin-top:0">Thơ bị chặn bởi Gemini không bao giờ được vẽ; ảnh bị bộ lọc an toàn chặn không bao giờ được lưu. Cả hai vẫn tính vào hạn mức mỗi ngày của người dùng và không tính vào tỉ lệ lỗi hệ thống.</p>
            </div>
            <div class="table-scroll">
            <table class="admin-table">
                <thead><tr><th>Thời điểm</th><th>Người dùng</th><th>Nguồn</th><th>Nhóm</th><th>Nội dung</th></tr></thead>
                <tbody>
                <?php foreach ($mod_recent as $m): ?>
                    <tr>
                        <td class="num"><?= date('d/m H:i', strtotime((string)$m['created_at'])) ?></td>
                        <td><?= htmlspecialchars((string)($m['username'] ?? '—')) ?></td>
                        <td><?= $m['source'] === 'gemini' ? 'Thơ' : 'Ảnh' ?></td>
                        <td><?= htmlspecialchars(MOD_LABELS[$m['category']] ?? $m['category']) ?></td>
                        <td><?= htmlspecialchars((string)$m['excerpt']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$mod_recent): ?><tr><td colspan="5" class="muted">Chưa có nội dung nào bị chặn.</td></tr><?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>

        <div class="admin-section">
            <h2>Lỗi gần đây (không tính người dùng tự hủy)</h2>
            <div class="table-scroll">
            <table class="admin-table">
                <thead><tr><th>#</th><th>Thời điểm</th><th>Người dùng</th><th>Bài thơ</th><th>Thông báo lỗi</th></tr></thead>
                <tbody>
                <?php foreach ($fails as $f): ?>
                    <tr>
                        <td><?= (int)$f['id'] ?></td>
                        <td class="num"><?= date('d/m H:i', strtotime((string)$f['created_at'])) ?></td>
                        <td><?= htmlspecialchars((string)($f['username'] ?? '—')) ?></td>
                        <td><?= htmlspecialchars(mb_strimwidth(str_replace("\n", ' / ', (string)$f['poem']), 0, 70, '…', 'UTF-8')) ?></td>
                        <td><?= htmlspecialchars((string)$f['error_message']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$fails): ?><tr><td colspan="5" class="muted">Không có lỗi nào.</td></tr><?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>

        <div class="admin-section" id="users">
            <h2>Người dùng (100 người mới nhất)</h2>
            <div class="table-scroll">
            <table class="admin-table">
                <thead><tr><th>#</th><th>Tên đăng nhập</th><th>Email</th><th class="num">Ảnh</th><th class="num">Tham gia</th><th>Vai trò</th><th>Email</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($users as $usr): ?>
                    <tr>
                        <td><?= (int)$usr['id'] ?></td>
                        <td><?= htmlspecialchars((string)$usr['username']) ?></td>
                        <td><?= htmlspecialchars((string)$usr['email']) ?></td>
                        <td class="num"><?= (int)$usr['n'] ?></td>
                        <td class="num"><?= $usr['created_at'] ? date('d/m/Y', strtotime((string)$usr['created_at'])) : '—' ?></td>
                        <td><?= (int)$usr['is_admin'] === 1 ? 'Quản trị' : 'Thành viên' ?></td>
                        <td>
                            <?php if ((int)$usr['email_verified'] === 1): ?>Đã xác minh
                            <?php else: ?><span class="tag warn">Chưa xác minh</span>
                                <form method="post" action="admin.php" style="display:inline" onsubmit="return confirm('Xác minh email của người dùng này thủ công?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                    <input type="hidden" name="action" value="verify_user">
                                    <input type="hidden" name="user_id" value="<?= (int)$usr['id'] ?>">
                                    <button type="submit" class="reset-btn">Xác minh</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td class="num">
                            <form method="post" action="admin.php" onsubmit="return confirm('Đặt lại mật khẩu của <?= htmlspecialchars(addslashes((string)$usr['username']), ENT_QUOTES) ?>? Mật khẩu cũ sẽ không dùng được nữa.');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="reset_password">
                                <input type="hidden" name="user_id" value="<?= (int)$usr['id'] ?>">
                                <button type="submit" class="reset-btn">Đặt lại mật khẩu</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$users): ?><tr><td colspan="8" class="muted">Chưa có dữ liệu.</td></tr><?php endif; ?>
                </tbody>
            </table>
            </div>
            <p class="hint">Dùng khi người dùng quên mật khẩu: hệ thống chưa gửi được email nên quản trị viên cấp mật khẩu tạm giúp.</p>
        </div>
    </main>
</body>
</html>

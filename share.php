<?php
// Trang xem ảnh công khai qua liên kết chia sẻ (không cần đăng nhập). Chỉ hiện ảnh + bài thơ + phong cách + ngày tạo.
// Prompt, seed và cách AI hiểu bài thơ KHÔNG bao giờ hiển thị ở đây. Tên người tạo chỉ hiện nếu họ chọn "Hiện trong Cộng đồng".
require 'auth.php';
require_once 'catalog.php';
require_once 'social_ui.php';

$logged = isset($_SESSION['user_id']);
$uid    = $logged ? (int)$_SESSION['user_id'] : 0;
if ($logged && empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

$token = (string)($_GET['t'] ?? '');
$img = null;
if (preg_match('/^[a-f0-9]{32}$/', $token)) {
    try {
        $st = $pdo->prepare("SELECT i.id, i.user_id, i.prompt, i.image_url, i.genre, i.created_at, i.is_public, u.username,
                                    (SELECT COUNT(*) FROM image_votes v WHERE v.image_id = i.id AND v.value = 1)  AS likes,
                                    (SELECT COUNT(*) FROM image_votes v WHERE v.image_id = i.id AND v.value = -1) AS dislikes,
                                    COALESCE((SELECT v.value FROM image_votes v WHERE v.image_id = i.id AND v.user_id = ?), 0) AS my_vote,
                                    (SELECT COUNT(*) FROM image_reports r WHERE r.image_id = i.id AND r.reporter_id = ?) AS my_report
                               FROM images i LEFT JOIN users u ON u.id = i.user_id
                              WHERE i.share_token = ? AND i.hidden_at IS NULL");
        $st->execute([$uid, $uid, $token]);
        $img = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('THOVIET share: ' . $e->getMessage());
    }
}
if (!$img) { http_response_code(404); }

$url   = $img ? image_public_url((string)$img['image_url']) : '';
$poem  = $img ? (string)$img['prompt'] : '';
$label = $img ? (genre_labels()[(string)$img['genre']] ?? null) : null;
$title = $img ? 'Tranh từ thơ — ' . mb_strimwidth(str_replace("\n", ' / ', $poem), 0, 60, '…', 'UTF-8') : 'Không tìm thấy ảnh';
$abs   = (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - <?= htmlspecialchars($title) ?></title>
    <meta name="robots" content="noindex">
    <?php if ($img): ?>
    <meta property="og:title" content="<?= htmlspecialchars($title) ?>">
    <meta property="og:type" content="website">
    <meta property="og:image" content="<?= htmlspecialchars($abs . $url) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="main-layout">

    <?php render_nav('community'); ?>

    <main class="page-wrapper">
        <?php if ($img): ?>
            <div class="share-view">
                <div class="share-image"><img src="<?= htmlspecialchars($url) ?>" alt="Tranh tạo từ bài thơ"></div>
                <div class="share-info">
                    <p class="share-poem"><?= nl2br(htmlspecialchars($poem)) ?></p>
                    <p class="muted-line">
                        <?= $label ? 'Phong cách: ' . htmlspecialchars($label) . ' · ' : '' ?>
                        <?= date('d/m/Y', strtotime((string)$img['created_at'])) ?>
                        <?= ((int)$img['is_public'] === 1 && $img['username']) ? ' · Tạo bởi ' . htmlspecialchars((string)$img['username']) : '' ?>
                    </p>
                    <?= render_social_bar([
                        'id' => $img['id'], 'likes' => $img['likes'], 'dislikes' => $img['dislikes'], 'my_vote' => $img['my_vote'],
                        'my_report' => $img['my_report'], 'is_own' => $uid > 0 && (int)$img['user_id'] === $uid, 'is_public' => (int)$img['is_public'] === 1,
                    ]) ?>
                    <a href="create.php" class="btn-small share-cta">Tạo ảnh từ thơ của bạn</a>
                </div>
            </div>
        <?php else: ?>
            <div class="share-missing">
                <h1>Không tìm thấy ảnh</h1>
                <p>Liên kết này không tồn tại hoặc chủ sở hữu đã ngừng chia sẻ.</p>
                <a href="community.php" class="btn-small share-cta">Xem trang Cộng đồng</a>
            </div>
        <?php endif; ?>
    </main>

    <?php if ($img): render_report_modal(); social_script($logged); endif; ?>
</body>
</html>

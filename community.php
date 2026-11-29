<?php
// Thư viện cộng đồng: các ảnh mà chủ sở hữu CHỦ ĐỘNG chọn "Hiện trong Cộng đồng". Ai cũng xem được, không cần đăng nhập.
// Đăng nhập mới được thích / không thích / báo cáo (không áp dụng cho ảnh của chính mình).
require 'auth.php';
require_once 'catalog.php';
require_once 'social_ui.php';

$logged = isset($_SESSION['user_id']);
$uid    = $logged ? (int)$_SESSION['user_id'] : 0;
if ($logged && empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }

$per_page = 24;
$sort  = (($_GET['sort'] ?? '') === 'top') ? 'top' : 'new';
$total = 0;
$rows = [];
$db_error = false;
$pages = 1; $page = 1;
try {
    $total = (int)$pdo->query("SELECT COUNT(*) FROM images i WHERE " . PUBLIC_IMAGE_COND)->fetchColumn();
    $pages = max(1, (int)ceil($total / $per_page));
    $page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
    $offset = ($page - 1) * $per_page;
    // "Được thích nhiều" = (số thích − số không thích), hòa thì ảnh mới hơn đứng trước.
    $order = ($sort === 'top') ? "score DESC, i.created_at DESC, i.id DESC" : "i.created_at DESC, i.id DESC";
    $st = $pdo->prepare("SELECT i.id, i.user_id, i.prompt, i.image_url, i.genre, i.share_token, i.created_at, u.username,
                                (SELECT COUNT(*) FROM image_votes v WHERE v.image_id = i.id AND v.value = 1)  AS likes,
                                (SELECT COUNT(*) FROM image_votes v WHERE v.image_id = i.id AND v.value = -1) AS dislikes,
                                (SELECT COALESCE(SUM(v.value), 0) FROM image_votes v WHERE v.image_id = i.id) AS score,
                                COALESCE((SELECT v.value FROM image_votes v WHERE v.image_id = i.id AND v.user_id = :u1), 0) AS my_vote,
                                (SELECT COUNT(*) FROM image_reports r WHERE r.image_id = i.id AND r.reporter_id = :u2) AS my_report
                           FROM images i LEFT JOIN users u ON u.id = i.user_id
                          WHERE " . PUBLIC_IMAGE_COND . "
                          ORDER BY $order LIMIT $per_page OFFSET $offset");
    $st->execute([':u1' => $uid, ':u2' => $uid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('THOVIET community: ' . $e->getMessage());
    $db_error = true;
}
$labels = genre_labels();

function community_url(array $over = []): string {
    global $sort, $page;
    $p = array_merge(['sort' => $sort, 'page' => $page], $over);
    $q = [];
    if ($p['sort'] === 'top') $q['sort'] = 'top';
    if ((int)$p['page'] > 1)  $q['page'] = (int)$p['page'];
    return 'community.php' . ($q ? '?' . http_build_query($q) : '');
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Cộng đồng</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="main-layout">

    <?php render_nav('community'); ?>

    <main class="page-wrapper">
        <div class="page-head">
            <div>
                <h1>Cộng đồng</h1>
                <p>Những tác phẩm được tác giả chọn chia sẻ công khai · <strong><?= $total ?></strong> ảnh</p>
            </div>
            <div class="sort-tabs" role="tablist" aria-label="Sắp xếp">
                <a href="<?= community_url(['sort' => 'new', 'page' => 1]) ?>" class="<?= $sort === 'new' ? 'active' : '' ?>">Mới nhất</a>
                <a href="<?= community_url(['sort' => 'top', 'page' => 1]) ?>" class="<?= $sort === 'top' ? 'active' : '' ?>">Được thích nhiều</a>
            </div>
        </div>

        <?php if ($db_error): ?>
            <div class="alert alert-error">Không đọc được dữ liệu. Bạn đã import lại schema.sql chưa?</div>
        <?php elseif (!$rows): ?>
            <div class="share-missing">
                <h1>Chưa có tác phẩm nào được chia sẻ</h1>
                <p>Hãy là người đầu tiên: mở một ảnh trong Thư Viện và bật "Hiện trong Cộng đồng".</p>
            </div>
        <?php else: ?>
            <div class="community-grid">
                <?php foreach ($rows as $r): ?>
                    <article class="community-card">
                        <a class="community-thumb" href="share.php?t=<?= htmlspecialchars((string)$r['share_token']) ?>">
                            <img src="<?= htmlspecialchars(image_public_url((string)$r['image_url'])) ?>" loading="lazy" alt="Tranh từ thơ">
                        </a>
                        <div class="community-body">
                            <a class="community-poem" href="share.php?t=<?= htmlspecialchars((string)$r['share_token']) ?>"
                               title="<?= htmlspecialchars(str_replace("\n", ' / ', (string)$r['prompt'])) ?>"><?= htmlspecialchars(mb_strimwidth(str_replace("\n", ' / ', (string)$r['prompt']), 0, 140, '…', 'UTF-8')) ?></a>
                            <div class="community-meta">
                                <span class="community-author"><?= htmlspecialchars((string)($r['username'] ?? '—')) ?></span>
                                <?= isset($labels[(string)$r['genre']]) ? '<span class="community-genre">' . htmlspecialchars($labels[(string)$r['genre']]) . '</span>' : '' ?>
                            </div>
                            <?= render_social_bar([
                                'id' => $r['id'], 'likes' => $r['likes'], 'dislikes' => $r['dislikes'], 'my_vote' => $r['my_vote'],
                                'my_report' => $r['my_report'], 'is_own' => $uid > 0 && (int)$r['user_id'] === $uid, 'is_public' => true,
                            ]) ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($pages > 1): ?>
            <nav class="pager" aria-label="Phân trang">
                <?php if ($page > 1): ?><a href="<?= community_url(['page' => $page - 1]) ?>">‹ Trước</a><?php else: ?><span class="disabled">‹ Trước</span><?php endif; ?>
                <span class="current"><?= $page ?> / <?= $pages ?></span>
                <?php if ($page < $pages): ?><a href="<?= community_url(['page' => $page + 1]) ?>">Sau ›</a><?php else: ?><span class="disabled">Sau ›</span><?php endif; ?>
            </nav>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <?php render_report_modal(); social_script($logged); ?>
</body>
</html>

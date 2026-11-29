<?php
// Trang chủ: giới thiệu ngắn gọn hệ thống sinh ảnh từ thơ. Trang tạo ảnh nằm ở create.php.
require 'auth.php';
require_once 'catalog.php';
require_once 'social.php';

$logged = isset($_SESSION['user_id']);

// Vài tác phẩm công khai nổi bật để minh họa (nếu cộng đồng đã có ảnh). Lỗi CSDL thì chỉ bỏ qua phần này.
$showcase = [];
try {
    $showcase = $pdo->query("SELECT i.prompt, i.image_url, i.share_token,
                                    COALESCE((SELECT SUM(v.value) FROM image_votes v WHERE v.image_id = i.id), 0) AS score
                               FROM images i
                              WHERE " . PUBLIC_IMAGE_COND . "
                              ORDER BY score DESC, i.created_at DESC, i.id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('THOVIET index showcase: ' . $e->getMessage());
}
$start_href = $logged ? 'create.php' : 'register.php';
$start_text = $logged ? 'Bắt đầu tạo ảnh' : 'Đăng ký để bắt đầu';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Tranh từ thơ Việt</title>
    <meta name="description" content="THOVIET chuyển câu thơ, ca dao tiếng Việt thành tranh minh họa bằng trí tuệ nhân tạo.">
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="main-layout">

    <?php render_nav('index'); ?>

    <main class="home-wrapper">

        <section class="home-hero">
            <div class="home-hero-text">
                <p class="home-kicker">Hệ thống sinh ảnh từ thơ</p>
                <h1>Từ một câu thơ,<br>thành một bức tranh.</h1>
                <p class="home-lead">THOVIET đọc hiểu thơ, ca dao tiếng Việt, kể cả những hình ảnh ẩn dụ, rồi vẽ thành tranh minh họa mang đậm cảnh sắc và con người Việt Nam. Bạn chỉ cần nhập thơ, không cần viết mô tả hay biết tiếng Anh.</p>
                <div class="home-cta">
                    <a href="<?= $start_href ?>" class="btn-small"><?= $start_text ?></a>
                    <a href="community.php" class="home-link">Xem tác phẩm của cộng đồng</a>
                </div>
            </div>
            <figure class="home-poem">
                <blockquote>
                    Công cha như núi Thái Sơn<br>
                    Nghĩa mẹ như nước trong nguồn chảy ra
                </blockquote>
                <figcaption>Ca dao. Hệ thống hiểu đây là phép so sánh nên sẽ vẽ ngọn núi và dòng suối, không vẽ người cha.</figcaption>
            </figure>
        </section>

        <section class="home-section">
            <h2>Cách hoạt động</h2>
            <ol class="home-steps">
                <li>
                    <span class="home-step-no">1</span>
                    <h3>Nhập thơ</h3>
                    <p>Gõ hoặc dán một bài thơ, vài câu ca dao, hay chọn thơ mẫu có sẵn. Mỗi câu một dòng càng tốt.</p>
                </li>
                <li>
                    <span class="home-step-no">2</span>
                    <h3>AI đọc hiểu</h3>
                    <p>Mô hình ngôn ngữ phân tích bài thơ: cảnh vật, nhân vật, thời gian, màu sắc, và kiểm tra nội dung có phù hợp hay không.</p>
                </li>
                <li>
                    <span class="home-step-no">3</span>
                    <h3>Vẽ tranh</h3>
                    <p>Stable Diffusion vẽ bức tranh theo phong cách bạn chọn. Ảnh được lưu vào thư viện riêng, và bạn có thể chia sẻ lên cộng đồng.</p>
                </li>
            </ol>
        </section>

        <section class="home-section">
            <h2>Sáu phong cách vẽ</h2>
            <p class="home-sub">Để AI tự chọn theo nội dung bài thơ, hoặc tự chọn một phong cách để so sánh cùng một bài thơ ở các cách vẽ khác nhau.</p>
            <ul class="home-styles">
                <?php foreach (STYLE_CATALOG as [$name, $desc]): ?>
                    <li><strong><?= htmlspecialchars($name) ?></strong><span><?= htmlspecialchars($desc) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>

        <?php if ($showcase): ?>
        <section class="home-section">
            <h2>Từ cộng đồng</h2>
            <div class="home-showcase">
                <?php foreach ($showcase as $s): ?>
                    <a class="home-shot" href="share.php?t=<?= htmlspecialchars((string)$s['share_token']) ?>">
                        <img src="<?= htmlspecialchars(image_public_url((string)$s['image_url'])) ?>" loading="lazy" alt="Tranh từ thơ">
                        <span><?= htmlspecialchars(mb_strimwidth(str_replace("\n", ' / ', (string)$s['prompt']), 0, 70, '…', 'UTF-8')) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="home-section home-notes">
            <h2>Lưu ý khi sử dụng</h2>
            <ul>
                <li>Hệ thống kiểm duyệt nội dung: thơ hoặc ảnh không phù hợp sẽ bị từ chối, và ảnh bị báo cáo vi phạm có thể bị gỡ khỏi cộng đồng.</li>
                <li>Mỗi tài khoản có hạn mức số ảnh được tạo mỗi ngày để mọi người cùng dùng được.</li>
                <li>Ảnh chỉ hiện ở cộng đồng khi chính bạn chọn chia sẻ. Xem thêm ở <a href="guide.php" class="auth-link">Hướng dẫn</a> và <a href="terms.php" class="auth-link">Điều khoản dịch vụ</a>.</li>
            </ul>
        </section>

        <section class="home-end">
            <h2>Thử với bài thơ của bạn</h2>
            <a href="<?= $start_href ?>" class="btn-small"><?= $start_text ?></a>
        </section>

    </main>
    <?php render_footer('index'); ?>
</body>
</html>

<?php
// Biểu tượng THOVIET: bông sen (gợi "Trong đầm gì đẹp bằng sen") trên nền ấm, kèm nét mực lượn như mặt nước / nét bút thư pháp.
function logo_mark(int $size = 38): string {
    return '<span class="logo-mark" aria-hidden="true"><svg width="' . $size . '" height="' . $size . '" viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg">'
        . '<rect width="48" height="48" rx="13" fill="#cd853f"/>'
        . '<path d="M24 9c6.2 5.6 6.6 15.4 0 22.5C17.4 24.4 17.8 14.6 24 9z" fill="#fff"/>'
        . '<path d="M23 32C13.500 31.300 8.500 24.500 7.500 17.500c8.200.4 13.500 5.600 15.500 14.500z" fill="#fff" fill-opacity=".88"/>'
        . '<path d="M25 32c9.500-.7 14.500-7.500 15.500-14.500-8.200.4-13.500 5.600-15.500 14.500z" fill="#fff" fill-opacity=".88"/>'
        . '<path d="M9 38.500c4.500-3 9-3 13.500 0s9 3 13.500 0 2.500-1.400 3-1.700" fill="none" stroke="#fff" stroke-width="2.600" stroke-linecap="round"/>'
        . '</svg></span>';
}

// Thanh menu DÙNG CHUNG cho mọi trang: gọi  render_nav('gallery');  thay vì chép khối HTML vào từng trang.
// $active: 'index' (trang chủ) | 'create' (tạo ảnh) | 'gallery' | 'community' | 'guide' | 'about' | 'admin' | 'account' | '' (không mục nào sáng).
function render_nav(string $active = ''): void {
    $logged = isset($_SESSION['user_id']);
    if ($logged && empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));   // cần cho nút Đăng xuất (POST + CSRF)
    }

    $items = [
        'index'     => ['index.php',     'Trang Chủ'],
        'create'    => ['create.php',    'Tạo Ảnh'],
        'gallery'   => ['gallery.php',   'Thư Viện'],
        'community' => ['community.php', 'Cộng Đồng'],
        'guide'     => ['guide.php',     'Hướng Dẫn'],
        'about'     => ['about.php',     'Giới Thiệu'],
    ];
    if (function_exists('is_admin') && is_admin()) {
        $items['admin'] = ['admin.php', 'Thống Kê'];   // chỉ quản trị viên mới thấy
    }
    ?>
    <style>.logo-mark { display: inline-flex; line-height: 0; flex-shrink: 0; } .logo-mark svg { display: block; }</style>
    <nav class="navbar">
        <a href="index.php" class="logo">
            <?= logo_mark(38) ?>
            THOVIET
        </a>
        <ul class="nav-links">
            <?php foreach ($items as $key => [$href, $label]): ?>
                <li<?= $key === $active ? ' class="active"' : '' ?>><a href="<?= $href ?>"><?= $label ?></a></li>
            <?php endforeach; ?>
        </ul>
        <div class="nav-actions">
            <?php if ($logged): ?>
                <a href="account.php" class="nav-user" title="Tài khoản của tôi">Chào, <?= htmlspecialchars((string)($_SESSION['username'] ?? '')) ?></a>
                <form method="post" action="logout.php" class="logout-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['csrf_token']) ?>">
                    <button type="submit" class="logout-btn">Đăng xuất</button>
                </form>
            <?php else: ?>
                <a href="login.php" class="nav-login">Đăng nhập</a>
                <a href="register.php" class="btn-small">Đăng ký</a>
            <?php endif; ?>
        </div>
    </nav>
    <?php
}

// Footer DÙNG CHUNG cho các trang giới thiệu / hướng dẫn (index, about, guide, terms): gọi  render_footer();  ngay trước </body>.
// Trang công cụ (Tạo ảnh, Thư viện, ...) và trang đăng nhập KHÔNG gọi hàm này nên không có footer.
function render_footer(string $page = ''): void {
    $github = 'https://github.com/ngodinhpho';
    ?>
    <style>
        /* Các trang có footer cuộn nguyên trang (thanh menu dính trên cùng), footer nằm ở cuối nội dung */
        body.main-layout { height: auto; min-height: 100vh; overflow: visible; }
        body.main-layout .navbar { position: sticky; top: 0; z-index: 50; }
        body.main-layout .home-wrapper,
        body.main-layout .terms-wrapper { height: auto; flex: 1 0 auto; overflow: visible; }
        body.main-layout .terms-container { height: auto; overflow: visible; }

        .site-footer { flex-shrink: 0; background: var(--bg-main); border-top: 1px solid var(--border-color); color: var(--text-muted); font-size: 14px; }
        .site-footer a { color: var(--text-muted); text-decoration: none; transition: color .2s; }
        .site-footer a:hover { color: var(--primary-blue); }
        .site-footer-inner { max-width: 1200px; margin: 0 auto; padding: 48px 30px 0; display: grid; grid-template-columns: minmax(200px, 1.1fr) 1px repeat(4, minmax(0, 1fr)); gap: 0 40px; align-items: start; }
        .site-footer-brand .brand-name { display: flex; align-items: center; gap: 10px; color: var(--text-main); font-size: 22px; font-weight: 800; letter-spacing: 1.5px; margin-bottom: 12px; }
        .site-footer-brand p { line-height: 1.7; max-width: 260px; }
        .site-footer-divider { align-self: stretch; background: var(--border-color); min-height: 150px; }
        .site-footer-col h4 { color: var(--text-main); font-size: 15px; font-weight: 700; margin-bottom: 16px; }
        .site-footer-col ul { list-style: none; }
        .site-footer-col li { margin-bottom: 12px; }
        .site-footer-bottom { max-width: 1200px; margin: 40px auto 0; padding: 18px 30px 22px; border-top: 1px solid var(--border-color); font-size: 13px; text-align: center; }
        @media (max-width: 1000px) {
            .site-footer-inner { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 28px 24px; padding: 36px 20px 0; }
            .site-footer-brand { grid-column: 1 / -1; }
            .site-footer-divider { display: none; }
            .site-footer-bottom { padding: 16px 20px 20px; margin-top: 28px; }
        }
        @media (max-width: 480px) { .site-footer-inner { grid-template-columns: 1fr; } }
    </style>
    <footer class="site-footer">
        <div class="site-footer-inner">
            <div class="site-footer-brand">
                <a href="index.php" class="brand-name"><?= logo_mark(36) ?>THOVIET</a>
                <p>Biến câu thơ, ca dao Việt Nam thành tranh nghệ thuật bằng AI.</p>
            </div>
            <div class="site-footer-divider" aria-hidden="true"></div>
            <div class="site-footer-col">
                <h4>Khám phá</h4>
                <ul>
                    <li><a href="create.php">Tạo ảnh mới</a></li>
                    <li><a href="gallery.php">Thư viện</a></li>
                    <li><a href="community.php">Cộng đồng</a></li>
                </ul>
            </div>
            <div class="site-footer-col">
                <h4>Học tập &amp; Tài nguyên</h4>
                <ul>
                    <li><a href="guide.php">Hướng dẫn sử dụng</a></li>
                    <li><a href="about.php">Giới thiệu dự án</a></li>
                </ul>
            </div>
            <div class="site-footer-col">
                <h4>Kết nối</h4>
                <ul>
                    <li><a href="<?= htmlspecialchars($github) ?>" target="_blank" rel="noopener noreferrer">GitHub</a></li>
                </ul>
            </div>
            <div class="site-footer-col">
                <h4>Pháp lý &amp; Chính sách</h4>
                <ul>
                    <li><a href="terms.php">Điều khoản dịch vụ</a></li>
                </ul>
            </div>
        </div>
        <div class="site-footer-bottom">© <?= date('Y') ?> THOVIET. Mọi quyền được bảo lưu.</div>
    </footer>
    <?php
}

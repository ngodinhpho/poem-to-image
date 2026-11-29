<?php
require 'auth.php';
require_once 'icons.php';
require_once 'catalog.php';
require_once 'social.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ==========================================
// 1. KIỂM TRA ĐĂNG NHẬP
// ==========================================
if (!isset($_SESSION['user_id'])) {
    // Nếu là request AJAX gọi ngầm thì báo lỗi JSON, nếu là load trang thì chuyển hướng
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Bạn chưa đăng nhập!']);
        exit();
    }
    header("Location: login.php");
    exit();
}

// ==========================================
// 2. XỬ LÝ LỆNH XÓA (CHẠY NGẦM) TÍCH HỢP
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $data = json_decode(file_get_contents('php://input'), true);

    // Kiểm tra xem đây có phải là lệnh xóa không
    if (isset($data['action']) && $data['action'] === 'delete' && isset($data['id'])) {

        if (!isset($data['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $data['csrf_token'])) {
            echo json_encode(['status' => 'error', 'message' => 'Phiên làm việc không hợp lệ, vui lòng tải lại trang!']);
            exit();
        }

        $image_id = $data['id'];
        $user_id = $_SESSION['user_id'];

        try {
            // Tìm ảnh trong DB của user này
            $stmt_sel = $pdo->prepare("SELECT image_url FROM images WHERE id = ? AND user_id = ?");
            $stmt_sel->execute([$image_id, $user_id]);
            $img = $stmt_sel->fetch(PDO::FETCH_ASSOC);

            if ($img) {
                // Xóa DB (kèm phiếu bình chọn và báo cáo của ảnh này)
                $pdo->beginTransaction();
                purge_image_social($pdo, [$image_id]);
                $stmt_del = $pdo->prepare("DELETE FROM images WHERE id = ? AND user_id = ?");
                $stmt_del->execute([$image_id, $user_id]);
                $pdo->commit();

                // Xóa file vật lý trong máy (đã chặn path traversal)
                remove_image_file((string)$img['image_url']);

                echo json_encode(['status' => 'success']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Không tìm thấy ảnh hoặc bạn không có quyền xóa!']);
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('THOVIET gallery delete: ' . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'Lỗi máy chủ, vui lòng thử lại sau.']);
        }
        
        // BẮT BUỘC DỪNG LẠI TẠI ĐÂY, không tải tiếp phần HTML bên dưới
        exit();
    }
}

// ==========================================
// 3. LOAD DỮ LIỆU HIỂN THỊ (GIAO DIỆN)
// ==========================================
$per_page = 20;
$filter   = (($_GET['filter'] ?? '') === 'fav') ? 'fav' : 'all';

// Thể loại do AI gán (khớp với STYLES trong prompt_engine.py). Ảnh cũ chưa có thể loại chỉ hiện ở "Tất cả thể loại".
$GENRES = genre_labels();
$q     = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100, 'UTF-8');
$genre = (isset($_GET['genre']) && isset($GENRES[$_GET['genre']])) ? $_GET['genre'] : '';
$sort  = (($_GET['sort'] ?? '') === 'old') ? 'old' : 'new';
$has_search = ($q !== '' || $genre !== '');

try {
    // Điều kiện chung (chủ sở hữu + tìm kiếm + thể loại) dùng cho cả đếm lẫn lấy danh sách.
    $conds  = ["user_id = ?"];
    $params = [$_SESSION['user_id']];
    if ($q !== '') {
        // Thoát % _ | để người dùng gõ ký tự đặc biệt vẫn tìm đúng chữ. Collation unicode_ci coi "co" ≈ "cô/cơ" nên gõ không dấu vẫn tìm được.
        $conds[]  = "prompt LIKE ? ESCAPE '|'";
        $params[] = '%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $q) . '%';
    }
    if ($genre !== '') {
        $conds[]  = "genre = ?";
        $params[] = $genre;
    }
    $base_where = implode(' AND ', $conds);

    // Đếm cho 2 tab: Tất cả / Yêu thích (theo đúng bộ lọc tìm kiếm hiện tại)
    $stmt = $pdo->prepare("SELECT COUNT(*) AS n_all, COALESCE(SUM(is_favorite), 0) AS n_fav FROM images WHERE $base_where");
    $stmt->execute($params);
    $counts    = $stmt->fetch(PDO::FETCH_ASSOC);
    $count_all = (int)$counts['n_all'];
    $count_fav = (int)$counts['n_fav'];

    $total_images = ($filter === 'fav') ? $count_fav : $count_all;
    $total_pages  = max(1, (int)ceil($total_images / $per_page));
    $page         = min(max(1, (int)($_GET['page'] ?? 1)), $total_pages);   // trang quá lớn → về trang cuối
    $offset       = ($page - 1) * $per_page;

    $where = $base_where . ($filter === 'fav' ? " AND is_favorite = 1" : "");
    $order = ($sort === 'old') ? "created_at ASC, id ASC" : "created_at DESC, id DESC";
    // $per_page và $offset đều là số nguyên do server tính, an toàn khi đưa thẳng vào câu lệnh.
    $stmt = $pdo->prepare("SELECT * FROM images WHERE $where ORDER BY $order LIMIT $per_page OFFSET $offset");
    $stmt->execute($params);
    $all_images = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('THOVIET gallery: ' . $e->getMessage());
    die("Không đọc được thư viện. Bạn đã chạy lại schema.sql để thêm cột mới (is_favorite, rating) chưa?");
}

// Dữ liệu cho hộp chi tiết (JavaScript), dựng từ chính các dòng của trang này.
$gallery_js = [];
foreach ($all_images as $im) {
    $gallery_js[(int)$im['id']] = [
        'url'     => image_public_url((string)$im['image_url']),
        'poem'    => (string)$im['prompt'],
        'interp'  => (string)($im['interpretation'] ?? ''),
        'final'   => (string)($im['final_prompt'] ?? ''),
        'neg'     => (string)($im['negative_prompt'] ?? ''),
        'genre'   => (string)($im['genre'] ?? ''),
        'seed'    => $im['seed'] ?? null,
        'secs'    => isset($im['gen_seconds']) ? round((float)$im['gen_seconds'], 1) : null,
        'created' => date('d/m/Y H:i', strtotime((string)$im['created_at'])),
        'share'      => !empty($im['share_token']),
        'sharePath'  => !empty($im['share_token']) ? app_base_path() . 'share.php?t=' . $im['share_token'] : null,
        'pub'        => (int)($im['is_public'] ?? 0),
        'hidden'     => !empty($im['hidden_at']) ? (string)($im['hidden_reason'] ?: 'Đã bị gỡ khỏi Cộng đồng do vi phạm chính sách.') : null,
        'clipPoem'   => isset($im['clip_poem'])   ? round((float)$im['clip_poem'], 3)   : null,
        'clipPrompt' => isset($im['clip_prompt']) ? round((float)$im['clip_prompt'], 3) : null,
    ];
}
$json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

// Tạo liên kết giữ nguyên bộ lọc hiện tại, chỉ đổi các tham số truyền vào.
function gallery_url(array $over = []): string {
    global $filter, $q, $genre, $sort, $page;
    $p = array_merge(['filter' => $filter, 'q' => $q, 'genre' => $genre, 'sort' => $sort, 'page' => $page], $over);
    $out = [];
    if ($p['filter'] === 'fav')   $out['filter'] = 'fav';
    if ($p['q'] !== '')           $out['q'] = $p['q'];
    if ($p['genre'] !== '')       $out['genre'] = $p['genre'];
    if ($p['sort'] === 'old')     $out['sort'] = 'old';
    if ((int)$p['page'] > 1)      $out['page'] = (int)$p['page'];
    return 'gallery.php' . ($out ? '?' . http_build_query($out) : '');
}

// Dãy số trang gọn: 1 … 4 5 [6] 7 8 … 20
function page_window(int $page, int $total): array {
    $pages = array_unique(array_filter([1, $total, $page - 2, $page - 1, $page, $page + 1, $page + 2],
        fn($p) => $p >= 1 && $p <= $total));
    sort($pages);
    $out = []; $prev = 0;
    foreach ($pages as $p) {
        if ($prev && $p - $prev > 1) $out[] = null;      // null = dấu "…"
        $out[] = $p;
        $prev = $p;
    }
    return $out;
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Thư Viện Của Tôi</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <style>
        .gallery-wrapper { 
            padding: 30px 40px; flex-grow: 1; display: flex; flex-direction: column; 
            max-width: 1850px; margin: 0 auto; width: 100%; height: calc(100vh - 75px); 
        }
        .gallery-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .gallery-header h1 { color: var(--text-main); font-size: 24px; font-weight: 700; text-transform: uppercase; letter-spacing: 1.5px; }
        .gallery-header p { color: var(--text-muted); font-size: 15px; }
        
        /* Lưới 5 cột chống xẹp */
        .full-gallery-grid { 
            display: grid; grid-template-columns: repeat(5, 1fr); gap: 30px; 
            grid-auto-rows: max-content; align-content: start; align-items: start;
            overflow-y: auto; padding-bottom: 40px; padding-right: 15px; flex: 1; min-height: 0;
        }

        @media (max-width: 1400px) { .full-gallery-grid { grid-template-columns: repeat(4, 1fr); } }
        @media (max-width: 1100px) { .full-gallery-grid { grid-template-columns: repeat(3, 1fr); } }

        .full-gallery-grid::-webkit-scrollbar { width: 8px; }
        .full-gallery-grid::-webkit-scrollbar-track { background: transparent; }
        .full-gallery-grid::-webkit-scrollbar-thumb { background: var(--border-color); border-radius: 4px; }
        .full-gallery-grid::-webkit-scrollbar-thumb:hover { background: var(--primary-blue); }

        /* Khung Thẻ Card */
        .lib-card { 
            background-color: var(--bg-panel); border-radius: 12px; overflow: hidden; 
            border: 1px solid var(--border-color); display: flex; flex-direction: column; 
            width: 100%; transition: transform 0.2s, box-shadow 0.2s; 
        }
        .lib-card:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(74,59,50,0.15); border-color: var(--primary-blue); }

        .lib-img-wrapper {
            width: 100%; aspect-ratio: 1 / 1; overflow: hidden; position: relative;
            cursor: pointer; border-bottom: 1px solid var(--border-color);
        }
        .lib-img-wrapper img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.3s ease; }
        .lib-card:hover .lib-img-wrapper img { transform: scale(1.06); }

        .lib-info { padding: 18px; display: flex; flex-direction: column; background-color: var(--bg-input); }
        .lib-title { font-size: 15px; font-weight: 600; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-bottom: 6px; }
        .lib-date { font-size: 13px; color: var(--text-main); margin-bottom: 16px; }

        .lib-actions {
            display: flex; justify-content: space-between; align-items: center; gap: 16px;
            border-top: 1px solid var(--border-color); padding-top: 14px;
        }
        .lib-actions-group { display: flex; align-items: center; gap: 16px; }
        .action-btn { background: transparent; border: none; color: var(--text-muted); cursor: pointer; transition: color 0.2s; display: flex; align-items: center; justify-content: center; padding: 0; text-decoration: none; }
        .action-btn svg { width: 22px; height: 22px; }
        .action-btn:hover { color: var(--text-main);; }
        .action-btn.download:hover { color: var(--primary-blue); }
        .action-btn.trash:hover { color: #b91c1c; }

        /* Tab lọc Tất cả / Yêu thích */
        .gallery-toolbar { display: flex; gap: 10px 16px; margin-bottom: 20px; flex-shrink: 0; flex-wrap: wrap; align-items: center; }
        .toolbar-tabs { display: flex; gap: 10px; }
        .toolbar-search { display: flex; gap: 10px; align-items: center; margin-left: auto; flex-wrap: wrap; }
        .toolbar-search input[type="search"], .toolbar-search select {
            padding: 8px 14px; border: 1px solid var(--border-color); border-radius: 20px;
            background-color: var(--bg-input); color: var(--text-main); font-size: 14px; font-family: inherit; outline: none; transition: 0.2s;
        }
        .toolbar-search input[type="search"] { width: 240px; }
        .toolbar-search input:focus, .toolbar-search select:focus { border-color: var(--primary-blue); }
        .search-btn {
            padding: 8px 18px; border: 1px solid var(--primary-blue); border-radius: 20px; background-color: var(--primary-blue);
            color: white; font-size: 14px; font-weight: 500; font-family: inherit; cursor: pointer; transition: 0.2s;
        }
        .search-btn:hover { background-color: var(--primary-hover); border-color: var(--primary-hover); }
        .clear-link { font-size: 13px; color: var(--text-muted); text-decoration: underline; }
        .clear-link:hover { color: var(--text-main); }

        /* Hộp chi tiết tác phẩm */
        .modal-overlay {
            display: none; position: fixed; inset: 0; z-index: 100; padding: 20px;
            background-color: rgba(74, 59, 50, 0.5); align-items: center; justify-content: center;
        }
        .modal-overlay.open { display: flex; }
        .modal-box {
            position: relative; display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr);
            width: min(1040px, 100%); max-height: 90vh; overflow: hidden;
            background-color: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px;
            box-shadow: 0 10px 30px rgba(74, 59, 50, 0.15);
        }
        .modal-image { background-color: var(--bg-main); display: flex; align-items: center; justify-content: center; min-height: 0; }
        .modal-image img { width: 100%; height: 100%; max-height: 90vh; object-fit: contain; }
        /* Phần chữ tự cuộn khi bài thơ/phân tích dài: đặt chiều cao tối đa để thanh cuộn xuất hiện (trước đây phần dưới bị cắt mất, không kéo xuống được). */
        .modal-body { padding: 26px 26px 22px; max-height: 90vh; overflow-y: auto; overscroll-behavior: contain; color: var(--text-main); font-size: 14px; line-height: 1.55; }
        .modal-overlay { overscroll-behavior: contain; }
        html.modal-open, html.modal-open body { overflow: hidden; }   /* không cho trang phía sau cuộn theo khi hộp đang mở */
        .modal-body h3 { font-size: 16px; font-weight: 700; margin-bottom: 14px; }
        .modal-body p { margin-bottom: 10px; }
        .modal-body strong { font-weight: 600; }
        .modal-body .pre { white-space: pre-line; }
        .modal-body .muted { color: var(--text-muted); font-size: 13px; }
        .modal-actions { display: flex; flex-wrap: wrap; gap: 10px 20px; margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--border-color); }
        .modal-actions a { display: flex; align-items: center; gap: 6px; color: var(--text-muted); font-size: 14px; text-decoration: none; transition: 0.2s; white-space: nowrap; }
        .modal-actions a:hover { color: var(--primary-blue); }
        .modal-actions svg { width: 20px; height: 20px; }
        .share-box { border-top: 1px solid var(--border-color); margin-top: 14px; padding-top: 12px; }
        .check-row { display: flex; gap: 8px; align-items: flex-start; font-size: 14px; margin-bottom: 8px; cursor: pointer; }
        .check-row input { accent-color: var(--primary-blue); margin-top: 3px; cursor: pointer; }
        .share-link-row { display: flex; gap: 8px; margin: 2px 0 10px; }
        .share-link-row input {
            flex: 1; min-width: 0; padding: 8px 12px; border: 1px solid var(--border-color); border-radius: 8px;
            background-color: var(--bg-input); color: var(--text-main); font-size: 13px; font-family: inherit;
        }
        .share-link-row .search-btn { padding: 8px 16px; font-size: 13px; }
        .modal-close {
            position: absolute; top: 10px; right: 12px; z-index: 2; width: 34px; height: 34px; border: none; border-radius: 50%;
            background-color: var(--bg-panel); color: var(--text-muted); font-size: 22px; line-height: 1; cursor: pointer; transition: 0.2s;
        }
        .modal-close:hover { color: var(--text-main); }
        @media (max-width: 800px) {
            .modal-box { grid-template-columns: 1fr; overflow-y: auto; }
            .modal-body { max-height: none; overflow: visible; }   /* màn hẹp: cả hộp cuộn một lần, không cuộn lồng nhau */
            .modal-image img { max-height: 45vh; }
        }
        /* Máy tính bảng / điện thoại: cuộn cả trang, bớt cột */
        @media (max-width: 1000px) {
            .gallery-wrapper { height: auto; padding: 20px 16px 30px; }
            .full-gallery-grid { overflow: visible; padding-right: 0; gap: 20px; }
            .gallery-header { flex-wrap: wrap; gap: 6px 20px; }
            .toolbar-search { margin-left: 0; width: 100%; }
            .toolbar-search input[type="search"] { flex: 1; width: auto; min-width: 140px; }
        }
        @media (max-width: 800px) { .full-gallery-grid { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 560px) {
            .full-gallery-grid { grid-template-columns: 1fr; }
            .toolbar-search { gap: 8px; }
            .toolbar-search input[type="search"] { flex: 1 1 100%; }      /* ô tìm kiếm chiếm cả hàng; 2 ô chọn + nút Tìm xuống hàng dưới */
            .toolbar-search select { flex: 1 1 0; min-width: 0; font-size: 13px; }
            .search-btn { flex: 0 0 auto; }
            .modal-overlay { padding: 10px; }
            .modal-body { padding: 20px 16px 16px; }
        }
        .filter-tab {
            padding: 8px 18px; border: 1px solid var(--border-color); border-radius: 20px;
            background-color: var(--bg-panel); color: var(--text-muted); font-size: 14px; font-weight: 500;
            text-decoration: none; transition: 0.2s;
        }
        .filter-tab:hover { border-color: var(--primary-blue); color: var(--text-main); }
        .filter-tab.active { background-color: var(--primary-blue); border-color: var(--primary-blue); color: white; }

        /* Phân trang */
        .pager { display: flex; justify-content: center; align-items: center; gap: 8px; padding: 14px 0 6px; flex-shrink: 0; }
        .pager a, .pager span {
            min-width: 38px; height: 38px; display: flex; align-items: center; justify-content: center;
            padding: 0 12px; border: 1px solid var(--border-color); border-radius: 8px;
            background-color: var(--bg-panel); color: var(--text-main); font-size: 14px; font-weight: 500;
            text-decoration: none; transition: 0.2s;
        }
        .pager a:hover { border-color: var(--primary-blue); color: var(--primary-blue); }
        .pager .current { background-color: var(--primary-blue); border-color: var(--primary-blue); color: white; }
        .pager .disabled { color: var(--text-muted); opacity: 0.5; }
        .pager .gap { border: none; background: transparent; min-width: auto; padding: 0 4px; color: var(--text-muted); }

        .empty-state { text-align: center; padding: 100px 20px; color: var(--text-muted); width: 100%; grid-column: 1 / -1; }
    </style>
</head>
<body class="main-layout">

    <?php render_nav('gallery'); ?>

    <main class="gallery-wrapper">
        <div class="gallery-header">
            <div>
                <h1>Thư Viện Của Tôi</h1>
                <p>Nơi lưu trữ những tác phẩm nghệ thuật do bạn sáng tạo</p>
            </div>
            <div style="color: var(--text-muted); font-size: 15px;">
                Tổng số: <strong id="totalCount" style="color: var(--text-main);"><?= $total_images ?></strong> tác phẩm
            </div>
        </div>

        <div class="gallery-toolbar">
            <div class="toolbar-tabs">
                <a class="filter-tab <?= $filter === 'all' ? 'active' : '' ?>" href="<?= gallery_url(['filter' => 'all', 'page' => 1]) ?>">Tất cả (<span id="cntAll"><?= $count_all ?></span>)</a>
                <a class="filter-tab <?= $filter === 'fav' ? 'active' : '' ?>" href="<?= gallery_url(['filter' => 'fav', 'page' => 1]) ?>">Yêu thích (<span id="cntFav"><?= $count_fav ?></span>)</a>
            </div>
            <form class="toolbar-search" method="get" action="gallery.php">
                <?php if ($filter === 'fav'): ?><input type="hidden" name="filter" value="fav"><?php endif; ?>
                <input type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Tìm theo nội dung thơ..." maxlength="100" aria-label="Tìm theo nội dung thơ">
                <select name="genre" onchange="this.form.submit()" aria-label="Lọc theo thể loại">
                    <option value="">Tất cả thể loại</option>
                    <?php foreach ($GENRES as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $genre === $key ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="sort" onchange="this.form.submit()" aria-label="Sắp xếp">
                    <option value="new" <?= $sort === 'new' ? 'selected' : '' ?>>Mới nhất</option>
                    <option value="old" <?= $sort === 'old' ? 'selected' : '' ?>>Cũ nhất</option>
                </select>
                <button type="submit" class="search-btn">Tìm</button>
                <?php if ($has_search): ?>
                    <a class="clear-link" href="<?= gallery_url(['q' => '', 'genre' => '', 'page' => 1]) ?>">Xóa bộ lọc</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="full-gallery-grid">
            <?php if($total_images == 0): ?>
                <div class="empty-state">
                    <svg style="width: 60px; height: 60px; margin-bottom: 20px; color: var(--text-muted);" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                      <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 001.5-1.5V6a1.5 1.5 0 00-1.5-1.5H3.75A1.5 1.5 0 002.25 6v12a1.5 1.5 0 001.5 1.5zm10.5-11.25h.008v.008h-.008V8.25zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" />
                    </svg>
                    <?php if ($has_search): ?>
                        <h3>Không tìm thấy tác phẩm nào phù hợp!</h3>
                        <p style="margin-top: 10px; margin-bottom: 25px;">Thử đổi từ khóa hoặc bỏ bớt bộ lọc.</p>
                        <a href="<?= gallery_url(['q' => '', 'genre' => '', 'filter' => 'all', 'page' => 1]) ?>" class="btn-small" style="text-decoration: none;">Xóa bộ lọc</a>
                    <?php elseif ($filter === 'fav'): ?>
                        <h3>Bạn chưa có ảnh yêu thích nào!</h3>
                        <p style="margin-top: 10px; margin-bottom: 25px;">Bấm biểu tượng trái tim dưới mỗi ảnh để lưu vào đây.</p>
                        <a href="<?= gallery_url(['filter' => 'all', 'page' => 1]) ?>" class="btn-small" style="text-decoration: none;">Xem tất cả ảnh</a>
                    <?php else: ?>
                        <h3>Bạn chưa tạo bức ảnh nào!</h3>
                        <p style="margin-top: 10px; margin-bottom: 25px;">Hãy vào trang Tạo Ảnh và bắt đầu sáng tạo bằng những câu thơ nhé.</p>
                        <a href="create.php" class="btn-small" style="text-decoration: none;">Tạo ảnh ngay</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php foreach($all_images as $img): ?>
                    <div class="lib-card" data-fav="<?= (int)($img['is_favorite'] ?? 0) ?>" data-rating="<?= (int)($img['rating'] ?? 0) ?>">
                        <div class="lib-img-wrapper" role="button" tabindex="0" title="Xem chi tiết"
                             onclick="openDetail(<?= (int)$img['id'] ?>)" onkeydown="if (event.key === 'Enter') openDetail(<?= (int)$img['id'] ?>)">
                            <img src="<?= htmlspecialchars(image_public_url((string)$img['image_url'])) ?>" loading="lazy" alt="Art">
                        </div>
                        
                        <div class="lib-info">
                            <div class="lib-title" title="<?= htmlspecialchars($img['prompt']) ?>">
                                <?= htmlspecialchars($img['prompt']) ?>
                            </div>
                            <div class="lib-date">
                                <?= date('M d, Y, g:i A', strtotime($img['created_at'])) ?> 
                            </div>
                            
                            <?php $fav = (int)($img['is_favorite'] ?? 0); $rating = (int)($img['rating'] ?? 0); ?>
                            <div class="lib-actions">
                                <div class="lib-actions-group">
                                    <button class="icon-btn fav <?= $fav === 1 ? 'active' : '' ?>" title="Yêu thích" onclick="toggleFavorite(<?= (int)$img['id'] ?>, this)"><?= icon('heart') ?></button>
                                    <button class="icon-btn like <?= $rating === 1 ? 'active' : '' ?>" title="Ảnh đẹp, đúng ý thơ" onclick="rateImage(<?= (int)$img['id'] ?>, 1, this)"><?= icon('thumb_up') ?></button>
                                    <button class="icon-btn dislike <?= $rating === -1 ? 'active' : '' ?>" title="Chưa đúng ý thơ" onclick="rateImage(<?= (int)$img['id'] ?>, -1, this)"><?= icon('thumb_down') ?></button>
                                </div>
                                <div class="lib-actions-group">
                                    <a href="create.php?reuse=<?= (int)$img['id'] ?>" class="icon-btn reuse" title="Dùng lại bài thơ này"><?= icon('reuse') ?></a>
                                    <a href="<?= htmlspecialchars(image_public_url((string)$img['image_url'])) ?>" download class="action-btn download" title="Tải xuống">
                                        <svg fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" />
                                        </svg>
                                    </a>
                                    <button class="action-btn trash" title="Xóa" onclick="deleteImage(<?= (int)$img['id'] ?>, this)">
                                        <svg fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0" />
                                        </svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php if ($total_pages > 1): ?>
        <nav class="pager" aria-label="Phân trang">
            <?php if ($page > 1): ?>
                <a href="<?= gallery_url(['page' => $page - 1]) ?>">‹ Trước</a>
            <?php else: ?>
                <span class="disabled">‹ Trước</span>
            <?php endif; ?>

            <?php foreach (page_window($page, $total_pages) as $p): ?>
                <?php if ($p === null): ?>
                    <span class="gap">…</span>
                <?php elseif ($p === $page): ?>
                    <span class="current"><?= $p ?></span>
                <?php else: ?>
                    <a href="<?= gallery_url(['page' => $p]) ?>"><?= $p ?></a>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($page < $total_pages): ?>
                <a href="<?= gallery_url(['page' => $page + 1]) ?>">Sau ›</a>
            <?php else: ?>
                <span class="disabled">Sau ›</span>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </main>

    <div class="modal-overlay" id="detailModal" role="dialog" aria-modal="true" aria-labelledby="mTitle">
        <div class="modal-box">
            <button type="button" class="modal-close" id="modalClose" aria-label="Đóng">&times;</button>
            <div class="modal-image"><img id="mImg" alt="Tác phẩm"></div>
            <div class="modal-body">
                <h3 id="mTitle">Chi tiết tác phẩm</h3>
                <p><strong>Bài thơ:</strong> <span class="pre" id="mPoem"></span></p>
                <p><strong>Cách AI hiểu bài thơ:</strong> <span id="mInterp"></span></p>
                <p><strong>Prompt gửi cho AI:</strong> <span id="mPrompt"></span></p>
                <p><strong>Prompt loại trừ:</strong> <span id="mNeg" class="muted"></span></p>
                <p><strong>Thể loại:</strong> <span id="mGenre"></span> · <strong>Seed:</strong> <span id="mSeed"></span> · <strong>Thời gian tạo:</strong> <span id="mSecs"></span></p>
                <p><strong>Độ khớp thơ–ảnh (CLIP):</strong> <span id="mClip"></span></p>
                <p><strong>Ngày tạo:</strong> <span id="mCreated"></span></p>
                <div class="share-box">
                    <label class="check-row"><input type="checkbox" id="mShareToggle"> <span>Chia sẻ qua liên kết (ai có liên kết đều xem được ảnh và bài thơ)</span></label>
                    <div class="share-link-row" id="mShareLinkRow" style="display: none;">
                        <input type="text" id="mShareUrl" readonly aria-label="Liên kết chia sẻ">
                        <button type="button" class="search-btn" id="mCopy">Sao chép</button>
                    </div>
                    <label class="check-row"><input type="checkbox" id="mPublicToggle"> <span>Hiện trong trang Cộng đồng (kèm tên đăng nhập của bạn)</span></label>
                    <p class="muted" id="mShareMsg"></p>
                </div>
                <div class="modal-actions">
                    <a id="mReuse" href="#"><?= icon('reuse') ?> Dùng lại bài thơ này</a>
                    <a id="mReuseSame" href="#"><?= icon('regen') ?> Dùng lại cả seed &amp; phong cách</a>
                    <a id="mDownload" href="#" download>
                        <svg fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg> Tải xuống
                    </a>
                </div>
            </div>
        </div>
    </div>

    <script>
        const csrfToken = "<?= $_SESSION['csrf_token'] ?>";
        const FILTER = <?= json_encode($filter) ?>;
        const galleryData = <?= json_encode($gallery_js, $json_flags) ?>;
        const GENRE_LABELS = <?= json_encode($GENRES, $json_flags) ?>;

        // ---- Hộp chi tiết tác phẩm ----
        const modal = document.getElementById('detailModal');
        let lastFocus = null;

        function setText(id, value) { document.getElementById(id).textContent = (value === null || value === undefined || value === '') ? '—' : value; }

        // ---- Chia sẻ ảnh ----
        let currentId = null;
        const shareToggle = document.getElementById('mShareToggle');
        const publicToggle = document.getElementById('mPublicToggle');
        const shareRow = document.getElementById('mShareLinkRow');

        function renderShare(d) {
            shareToggle.checked = !!d.share;
            publicToggle.checked = !!d.share && d.pub === 1;
            shareRow.style.display = d.share ? 'flex' : 'none';
            document.getElementById('mShareUrl').value = d.share ? location.origin + d.sharePath : '';
            // Ảnh bị gỡ vì vi phạm chính sách: khóa 2 ô tích và nói rõ lý do
            shareToggle.disabled = publicToggle.disabled = !!d.hidden;
            if (d.hidden) document.getElementById('mShareMsg').textContent = d.hidden;
        }
        async function changeShare(kind, checked) {
            const d = galleryData[currentId];
            const box = kind === 'share' ? shareToggle : publicToggle;
            const msg = document.getElementById('mShareMsg');
            shareToggle.disabled = publicToggle.disabled = true;
            try {
                const r = await postAction({ action: kind, id: currentId, value: checked ? 1 : 0 });
                d.share = !!r.share_token; d.sharePath = r.share_path; d.pub = r.is_public;
                msg.textContent = kind === 'share'
                    ? (checked ? 'Đã bật liên kết chia sẻ.' : 'Đã tắt chia sẻ — liên kết cũ không còn dùng được.')
                    : (checked ? 'Ảnh đã hiện trong trang Cộng đồng.' : 'Đã gỡ khỏi trang Cộng đồng.');
            } catch (error) {
                box.checked = !checked;               // hoàn lại ô tích khi lỗi
                msg.textContent = '';
                alert(error.message);
            } finally {
                shareToggle.disabled = publicToggle.disabled = false;
                renderShare(d);
            }
        }
        shareToggle.addEventListener('change', () => changeShare('share', shareToggle.checked));
        publicToggle.addEventListener('change', () => changeShare('public', publicToggle.checked));
        document.getElementById('mCopy').addEventListener('click', async () => {
            const input = document.getElementById('mShareUrl');
            const msg = document.getElementById('mShareMsg');
            let copied = false;
            try { await navigator.clipboard.writeText(input.value); copied = true; }
            catch (e) {                                           // trình duyệt cũ / trang không dùng https: thử cách cũ
                try { input.select(); copied = document.execCommand('copy'); } catch (e2) { copied = false; }
            }
            msg.textContent = copied ? 'Đã sao chép liên kết.' : 'Không tự sao chép được — hãy bôi đen ô liên kết rồi nhấn Ctrl+C.';
        });

        function openDetail(id) {
            const d = galleryData[id];
            if (!d) return;
            currentId = id;
            // textContent (không phải innerHTML) vì nội dung do AI sinh ra, không được tin cậy.
            document.getElementById('mImg').src = d.url;
            setText('mPoem', d.poem);
            setText('mInterp', d.interp);
            setText('mPrompt', d.final);
            setText('mNeg', d.neg);
            setText('mGenre', GENRE_LABELS[d.genre] || d.genre);
            setText('mSeed', d.seed);
            setText('mSecs', d.secs === null ? null : d.secs + ' giây');
            setText('mCreated', d.created);
            const clip = document.getElementById('mClip');
            clip.textContent = (d.clipPoem === null)
                ? 'Chưa chấm (chạy clip_eval.py)'
                : d.clipPoem + (d.clipPrompt === null ? '' : ' (so với prompt: ' + d.clipPrompt + ')') + ' — chỉ dùng để so sánh tương đối';
            document.getElementById('mReuse').href = 'create.php?reuse=' + encodeURIComponent(id);
            document.getElementById('mReuseSame').href = 'create.php?reuse=' + encodeURIComponent(id) + '&same=1';
            document.getElementById('mShareMsg').textContent = '';
            renderShare(d);
            document.getElementById('mDownload').href = d.url;
            lastFocus = document.activeElement;
            modal.classList.add('open');
            document.documentElement.classList.add('modal-open');
            document.getElementById('modalClose').focus();
        }
        function closeDetail() {
            modal.classList.remove('open');
            document.documentElement.classList.remove('modal-open');
            if (lastFocus) lastFocus.focus();
        }
        document.getElementById('modalClose').addEventListener('click', closeDetail);
        modal.addEventListener('click', (e) => { if (e.target === modal) closeDetail(); });   // bấm ra ngoài hộp để đóng
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal.classList.contains('open')) closeDetail(); });

        // Gửi thao tác yêu thích / đánh giá tới image_action.php
        async function postAction(payload) {
            const response = await fetch('image_action.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...payload, csrf_token: csrfToken })
            });
            let data;
            try { data = await response.json(); }
            catch (e) { throw new Error('Máy chủ trả về dữ liệu không hợp lệ.'); }
            if (data.status !== 'success') throw new Error(data.message || 'Có lỗi xảy ra.');
            return data;
        }

        function bumpCount(elemId, delta) {
            const el = document.getElementById(elemId);
            if (el) el.textContent = Math.max(0, parseInt(el.textContent, 10) + delta);
        }

        // Làm mờ rồi gỡ thẻ ảnh khỏi màn hình; hết ảnh trên trang thì tải lại để server chọn trang đúng/hiện trạng thái rỗng.
        function removeCard(card) {
            card.style.transition = "opacity 0.3s ease, transform 0.3s ease";
            card.style.opacity = "0";
            card.style.transform = "scale(0.9)";
            setTimeout(() => {
                card.remove();
                bumpCount('totalCount', -1);
                if (!document.querySelector('.lib-card')) location.reload();
            }, 300);
        }

        async function toggleFavorite(imageId, btn) {
            const card = btn.closest('.lib-card');
            const next = card.dataset.fav === '1' ? 0 : 1;
            btn.disabled = true;
            try {
                await postAction({ action: 'favorite', id: imageId, value: next });
                card.dataset.fav = String(next);
                btn.classList.toggle('active', next === 1);
                bumpCount('cntFav', next === 1 ? 1 : -1);
                if (FILTER === 'fav' && next === 0) removeCard(card);   // đang xem tab Yêu thích mà bỏ tim → gỡ khỏi danh sách
            } catch (error) {
                alert(error.message);
            } finally {
                btn.disabled = false;
            }
        }

        async function rateImage(imageId, value, btn) {
            const card = btn.closest('.lib-card');
            const now = parseInt(card.dataset.rating || '0', 10);
            const next = (now === value) ? 0 : value;                   // bấm lại nút đang sáng = bỏ đánh giá
            btn.disabled = true;
            try {
                await postAction({ action: 'rate', id: imageId, value: next });
                card.dataset.rating = String(next);
                card.querySelector('.icon-btn.like').classList.toggle('active', next === 1);
                card.querySelector('.icon-btn.dislike').classList.toggle('active', next === -1);
            } catch (error) {
                alert(error.message);
            } finally {
                btn.disabled = false;
            }
        }

        async function deleteImage(imageId, btnElement) {
            if (!confirm("Bạn có chắc chắn muốn xóa tác phẩm này vĩnh viễn?")) {
                return;
            }

            try {
                // Gọi API sang CHÍNH file gallery.php, báo rằng "tôi muốn thực hiện hành động xóa"
                const response = await fetch('gallery.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'delete', id: imageId, csrf_token: csrfToken })
                });

                const data = await response.json();

                if (data.status === 'success') {
                    const card = btnElement.closest('.lib-card');
                    bumpCount('cntAll', -1);
                    if (card.dataset.fav === '1') bumpCount('cntFav', -1);
                    removeCard(card);
                } else {
                    alert("Không thể xóa: " + data.message);
                }
            } catch (error) {
                console.error("Lỗi:", error);
                alert("Đã xảy ra lỗi kết nối khi xóa ảnh!");
            }
        }
    </script>
</body>
</html>
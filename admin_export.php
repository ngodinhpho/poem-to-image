<?php
// Xuất toàn bộ dữ liệu đánh giá ra CSV (mở được bằng Excel) để phân tích cho phần thực nghiệm. Chỉ quản trị viên.
require 'auth.php';

if (!isset($_SESSION['user_id']) || !is_admin()) {
    http_response_code(403);
    die('Bạn không có quyền truy cập.');
}
session_write_close();

// Chặn "CSV injection": ô bắt đầu bằng = + - @ sẽ bị Excel hiểu là công thức → thêm dấu ' phía trước.
function csv_safe($v): string {
    $v = (string)$v;
    return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
}

$stmt = $pdo->query("SELECT i.id, i.created_at, u.username, i.genre, i.prompt, i.final_prompt, i.seed, i.gen_seconds,
                            i.rating, i.is_favorite, i.clip_poem, i.clip_prompt
                       FROM images i LEFT JOIN users u ON u.id = i.user_id ORDER BY i.id");

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="thoviet_danh_gia_' . date('Ymd_His') . '.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // BOM để Excel đọc đúng tiếng Việt
fputcsv($out, ['id', 'created_at', 'username', 'genre', 'poem', 'final_prompt', 'seed', 'gen_seconds', 'rating', 'is_favorite', 'clip_poem', 'clip_prompt'], ',', '"', '\\');
while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
    fputcsv($out, [
        $r['id'], $r['created_at'], csv_safe($r['username'] ?? ''), $r['genre'], csv_safe($r['prompt']), csv_safe($r['final_prompt']),
        $r['seed'], $r['gen_seconds'], $r['rating'], $r['is_favorite'], $r['clip_poem'], $r['clip_prompt'],
    ], ',', '"', '\\');
}
fclose($out);

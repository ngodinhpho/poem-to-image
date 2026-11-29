<?php
// Ghi nhận thao tác của người dùng lên MỘT ảnh của chính họ: yêu thích, hoặc chấm 👍/👎.
//   {action:"favorite", id, value:0|1, csrf_token}
//   {action:"rate",     id, value:1|-1|0, csrf_token}      (0 = bỏ đánh giá)
//   {action:"share",    id, value:0|1,    csrf_token}      (1 = tạo liên kết công khai, 0 = thu hồi — liên kết cũ chết ngay)
//   {action:"public",   id, value:0|1,    csrf_token}      (1 = hiện trong trang Cộng đồng; tự bật liên kết nếu chưa có)
require_once __DIR__ . '/auth.php';
header('Content-Type: application/json; charset=utf-8');

function out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['status' => 'error', 'message' => 'Phương thức không hợp lệ.'], 405);
if (!isset($_SESSION['user_id']))          out(['status' => 'error', 'message' => 'Bạn chưa đăng nhập!'], 401);

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) out(['status' => 'error', 'message' => 'Dữ liệu gửi lên không hợp lệ.'], 400);

if (empty($_SESSION['csrf_token']) || !isset($data['csrf_token'])
    || !hash_equals($_SESSION['csrf_token'], (string)$data['csrf_token'])) {
    out(['status' => 'error', 'message' => 'Phiên làm việc không hợp lệ, vui lòng tải lại trang!'], 403);
}

$user_id = (int)$_SESSION['user_id'];
session_write_close();

$id     = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
$action = (string)($data['action'] ?? '');
$value  = filter_var($data['value'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1 || $value === false || $value === null) out(['status' => 'error', 'message' => 'Tham số không hợp lệ.'], 400);

if ($action === 'favorite') {
    if ($value !== 0 && $value !== 1) out(['status' => 'error', 'message' => 'Giá trị không hợp lệ.'], 400);
    $col = 'is_favorite';
    $db_value = $value;
} elseif ($action === 'rate') {
    if (!in_array($value, [-1, 0, 1], true)) out(['status' => 'error', 'message' => 'Giá trị không hợp lệ.'], 400);
    $col = 'rating';
    $db_value = $value === 0 ? null : $value;           // 0 = xóa đánh giá → NULL
} elseif ($action === 'share' || $action === 'public') {
    if ($value !== 0 && $value !== 1) out(['status' => 'error', 'message' => 'Giá trị không hợp lệ.'], 400);
    try {
        $chk = $pdo->prepare("SELECT share_token, is_public, hidden_at FROM images WHERE id = ? AND user_id = ?");
        $chk->execute([$id, $user_id]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) out(['status' => 'error', 'message' => 'Không tìm thấy ảnh hoặc bạn không có quyền!'], 404);

        // Ảnh đã bị gỡ vì vi phạm chính sách thì không được chia sẻ lại (chỉ quản trị viên mở khóa được)
        if (!empty($row['hidden_at']) && $value === 1) {
            out(['status' => 'error', 'message' => 'Ảnh này đã bị gỡ khỏi Cộng đồng do vi phạm chính sách nên không thể chia sẻ lại.'], 403);
        }
        $token = $row['share_token'];
        $pub   = (int)$row['is_public'];
        if ($action === 'share') {
            // Tắt chia sẻ = xóa token (liên kết cũ chết ngay) và gỡ khỏi Cộng đồng. Bật lại sẽ ra liên kết MỚI.
            if ($value === 1) { $token = $token ?: bin2hex(random_bytes(16)); }
            else              { $token = null; $pub = 0; }
        } else {
            if ($value === 1) { $token = $token ?: bin2hex(random_bytes(16)); $pub = 1; }
            else              { $pub = 0; }
        }
        $pdo->prepare("UPDATE images SET share_token = ?, is_public = ? WHERE id = ? AND user_id = ?")->execute([$token, $pub, $id, $user_id]);
    } catch (PDOException $e) {
        error_log('THOVIET image_action share: ' . $e->getMessage());
        out(['status' => 'error', 'message' => 'Không lưu được. Bạn đã chạy lại schema.sql để thêm cột mới chưa?'], 500);
    }
    out(['status' => 'success', 'id' => $id, 'share_token' => $token, 'is_public' => $pub,
         'share_path' => $token ? app_base_path() . 'share.php?t=' . $token : null]);
} else {
    out(['status' => 'error', 'message' => 'Hành động không hợp lệ.'], 400);
}

try {
    // Chỉ chủ sở hữu mới được thao tác (PDO MySQL trả rowCount()=0 khi giá trị không đổi nên phải SELECT trước).
    $chk = $pdo->prepare("SELECT id FROM images WHERE id = ? AND user_id = ?");
    $chk->execute([$id, $user_id]);
    if (!$chk->fetch()) out(['status' => 'error', 'message' => 'Không tìm thấy ảnh hoặc bạn không có quyền!'], 404);

    $pdo->prepare("UPDATE images SET {$col} = ? WHERE id = ? AND user_id = ?")->execute([$db_value, $id, $user_id]);
} catch (PDOException $e) {
    error_log('THOVIET image_action: ' . $e->getMessage());
    out(['status' => 'error', 'message' => 'Không lưu được. Bạn đã chạy lại schema.sql để thêm cột mới chưa?'], 500);
}

out(['status' => 'success', 'id' => $id, 'is_favorite' => $action === 'favorite' ? $value : null,
     'rating' => $action === 'rate' ? $value : null]);

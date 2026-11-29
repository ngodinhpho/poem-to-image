<?php
// Thao tác của người xem trên ảnh trong Cộng đồng.
//   {action:"vote",   id, value: 1|-1|0, csrf_token}                  (0 = bỏ phiếu)
//   {action:"report", id, reason, note?, csrf_token}
// Quy tắc: phải đăng nhập; không tự bình chọn/báo cáo ảnh của mình; chỉ tác động lên ảnh đang công khai.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/social.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['status' => 'error', 'message' => 'Phương thức không hợp lệ.'], 405);
if (!isset($_SESSION['user_id']))          out(['status' => 'error', 'message' => 'Bạn cần đăng nhập để thực hiện thao tác này.', 'login' => true], 401);

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) out(['status' => 'error', 'message' => 'Dữ liệu gửi lên không hợp lệ.'], 400);
if (empty($_SESSION['csrf_token']) || !isset($data['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$data['csrf_token'])) {
    out(['status' => 'error', 'message' => 'Phiên làm việc không hợp lệ, vui lòng tải lại trang!'], 403);
}
$uid = (int)$_SESSION['user_id'];
session_write_close();

$id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
$action = (string)($data['action'] ?? '');
if (!$id || $id < 1) out(['status' => 'error', 'message' => 'Tham số không hợp lệ.'], 400);

try {
    // Bình chọn: ảnh phải đang hiện ở Cộng đồng. Báo cáo: chỉ cần ảnh còn liên kết chia sẻ (ảnh chỉ chia sẻ qua liên kết cũng có thể vi phạm).
    $st = $pdo->prepare("SELECT i.user_id, i.is_public FROM images i WHERE i.id = ? AND i.share_token IS NOT NULL AND i.hidden_at IS NULL");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) out(['status' => 'error', 'message' => 'Ảnh không còn được chia sẻ.'], 404);
    if ((int)$row['user_id'] === $uid) out(['status' => 'error', 'message' => 'Bạn không thể bình chọn hoặc báo cáo ảnh của chính mình.'], 403);
    if ($action === 'vote' && (int)$row['is_public'] !== 1) out(['status' => 'error', 'message' => 'Chỉ bình chọn được ảnh đang hiện ở trang Cộng đồng.'], 404);

    if ($action === 'vote') {
        $value = filter_var($data['value'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($value, [-1, 0, 1], true)) out(['status' => 'error', 'message' => 'Giá trị không hợp lệ.'], 400);
        if ($value === 0) {
            $pdo->prepare("DELETE FROM image_votes WHERE image_id = ? AND user_id = ?")->execute([$id, $uid]);
        } else {
            // Một phiếu duy nhất cho mỗi (ảnh, người) — đổi ý thì ghi đè
            $pdo->prepare("INSERT INTO image_votes (image_id, user_id, value) VALUES (?, ?, ?)
                           ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([$id, $uid, $value]);
        }
        $st = $pdo->prepare("SELECT COALESCE(SUM(value = 1), 0) AS likes, COALESCE(SUM(value = -1), 0) AS dislikes FROM image_votes WHERE image_id = ?");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        out(['status' => 'success', 'id' => $id, 'likes' => (int)$c['likes'], 'dislikes' => (int)$c['dislikes'], 'my_vote' => $value]);
    }

    if ($action === 'report') {
        $reason = (string)($data['reason'] ?? '');
        if (!isset(REPORT_REASONS[$reason])) out(['status' => 'error', 'message' => 'Vui lòng chọn lý do báo cáo.'], 400);
        $note = mb_substr(trim((string)($data['note'] ?? '')), 0, 300, 'UTF-8');

        // Chống spam báo cáo: tối đa 20 báo cáo/giờ cho mỗi người
        $st = $pdo->prepare("SELECT COUNT(*) FROM image_reports WHERE reporter_id = ? AND created_at >= NOW() - INTERVAL 1 HOUR");
        $st->execute([$uid]);
        if ((int)$st->fetchColumn() >= 20) out(['status' => 'error', 'message' => 'Bạn báo cáo quá nhiều trong một giờ. Vui lòng thử lại sau.'], 429);

        $st = $pdo->prepare("INSERT IGNORE INTO image_reports (image_id, reporter_id, reason, note) VALUES (?, ?, ?, ?)");
        $st->execute([$id, $uid, $reason, $note === '' ? null : $note]);
        $is_new = $st->rowCount() === 1;

        // Đủ số người khác nhau báo cáo → tự gỡ khỏi Cộng đồng, chờ quản trị viên quyết định
        $hidden = false;
        $limit = report_autohide_threshold();
        if ($limit > 0) {
            $st = $pdo->prepare("SELECT COUNT(DISTINCT reporter_id) FROM image_reports WHERE image_id = ? AND status = 'open'");
            $st->execute([$id]);
            if ((int)$st->fetchColumn() >= $limit) {
                $pdo->prepare("UPDATE images SET is_public = 0, share_token = NULL, hidden_at = NOW(), hidden_reason = ?
                                WHERE id = ? AND hidden_at IS NULL")
                    ->execute(['Tự động gỡ: nhiều báo cáo, đang chờ quản trị viên xem', $id]);
                $hidden = true;
            }
        }
        out(['status' => 'success', 'id' => $id, 'already' => !$is_new, 'hidden' => $hidden,
             'message' => $is_new ? 'Cảm ơn bạn. Báo cáo đã được gửi tới quản trị viên.' : 'Bạn đã báo cáo ảnh này rồi.']);
    }

    out(['status' => 'error', 'message' => 'Hành động không hợp lệ.'], 400);
} catch (PDOException $e) {
    error_log('THOVIET community_action: ' . $e->getMessage());
    out(['status' => 'error', 'message' => 'Không lưu được. Bạn đã chạy lại schema.sql để thêm bảng mới chưa?'], 500);
}

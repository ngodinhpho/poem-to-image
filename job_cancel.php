<?php
// Hủy yêu cầu đang CHỜ trong hàng đợi (ảnh đã bắt đầu vẽ thì không hủy được).
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/queue.php';

$data    = read_authed_json();
$user_id = (int)$_SESSION['user_id'];
session_write_close();

$job_id = filter_var($data['job_id'] ?? null, FILTER_VALIDATE_INT);
if (!$job_id || $job_id < 1) json_out(['status' => 'error', 'message' => 'Mã yêu cầu không hợp lệ.'], 400);

try {
    // UPDATE có điều kiện: nếu worker vừa nhận job (queued → running) thì không hủy nữa — không bao giờ hủy giữa chừng.
    $st = $pdo->prepare("UPDATE jobs SET status='error', stage='error', finished_at=NOW(), error_message='Bạn đã hủy yêu cầu.'
                          WHERE id = ? AND user_id = ? AND status = 'queued'");
    $st->execute([$job_id, $user_id]);
    if ($st->rowCount() === 1) json_out(['status' => 'success']);

    $st = $pdo->prepare("SELECT status FROM jobs WHERE id = ? AND user_id = ?");
    $st->execute([$job_id, $user_id]);
    $status = $st->fetchColumn();
    if ($status === false) json_out(['status' => 'error', 'message' => 'Không tìm thấy yêu cầu.'], 404);
    json_out(['status' => 'error', 'message' => $status === 'running' ? 'Ảnh đang được vẽ nên không thể hủy nữa.' : 'Yêu cầu này đã kết thúc.'], 409);
} catch (PDOException $e) {
    error_log('THOVIET job_cancel: ' . $e->getMessage());
    json_out(['status' => 'error', 'message' => 'Không hủy được yêu cầu.'], 500);
}

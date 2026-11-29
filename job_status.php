<?php
// Trình duyệt hỏi: "yêu cầu số N của tôi đang ở đâu?"  (chỉ chủ của job mới xem được)
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/queue.php';

if (!isset($_SESSION['user_id'])) json_out(['status' => 'error', 'message' => 'Bạn chưa đăng nhập!'], 401);
$user_id = (int)$_SESSION['user_id'];
session_write_close();   // không giữ khóa phiên khi trình duyệt hỏi liên tục mỗi giây

$job_id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$job_id || $job_id < 1) json_out(['status' => 'error', 'message' => 'Mã yêu cầu không hợp lệ.'], 400);

try {
    $st = $pdo->prepare("SELECT * FROM jobs WHERE id = ? AND user_id = ?");
    $st->execute([$job_id, $user_id]);
    $job = $st->fetch(PDO::FETCH_ASSOC);
    if (!$job) json_out(['status' => 'error', 'message' => 'Không tìm thấy yêu cầu.'], 404);

    $out = [
        'id'    => (int)$job['id'],
        'state' => $job['status'],            // queued | running | done | error
        'stage' => $job['stage'],             // queued | reading | drawing | faces | finishing | done | error
        'step'  => (int)$job['step'],
        'total' => (int)$job['total'],
        'worker_alive' => worker_alive($pdo),
    ];

    if ($job['status'] === 'queued' || $job['status'] === 'running') {
        // Số yêu cầu đứng trước (kể cả ảnh đang được vẽ)
        $st = $pdo->prepare("SELECT COUNT(*) FROM jobs WHERE id < ? AND status IN ('queued','running')");
        $st->execute([$job_id]);
        $out['ahead'] = (int)$st->fetchColumn();
    } elseif ($job['status'] === 'error') {
        $out['message'] = (string)($job['error_message'] ?: 'Có lỗi xảy ra khi tạo ảnh.');
        $out['flagged'] = !empty($job['mod_flag']);        // bị chặn vì nội dung → vẫn tính vào hạn mức
    } elseif ($job['status'] === 'done' && $job['image_id']) {
        $st = $pdo->prepare("SELECT id, prompt, image_url, genre, seed, final_prompt, interpretation, is_favorite, rating
                               FROM images WHERE id = ? AND user_id = ?");
        $st->execute([$job['image_id'], $user_id]);
        if ($img = $st->fetch(PDO::FETCH_ASSOC)) {
            $out['image'] = [
                'id' => (int)$img['id'], 'url' => image_public_url((string)$img['image_url']), 'poem' => (string)$img['prompt'],
                'genre' => (string)$img['genre'], 'seed' => $img['seed'] === null ? null : (int)$img['seed'],
                'final' => (string)$img['final_prompt'], 'interp' => (string)$img['interpretation'],
                'fav' => (int)$img['is_favorite'], 'rating' => (int)($img['rating'] ?? 0),
            ];
        }
    }
} catch (PDOException $e) {
    error_log('THOVIET job_status: ' . $e->getMessage());
    json_out(['status' => 'error', 'message' => 'Không đọc được trạng thái. Bạn đã chạy schema.sql chưa?'], 500);
}

json_out(['status' => 'ok', 'job' => $out]);

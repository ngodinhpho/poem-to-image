<?php
// Bấm "Tạo ảnh" → file này CHỈ xếp một job vào hàng đợi rồi trả lời ngay (vài mili-giây).
// Việc vẽ ảnh do worker Python (ai_server.py) làm; trình duyệt hỏi job_status.php để biết tiến độ.
// user_id luôn lấy từ SESSION, không bao giờ tin dữ liệu do trình duyệt gửi.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/queue.php';
require_once __DIR__ . '/catalog.php';

$data = read_authed_json();

$poem = trim((string)($data['poem'] ?? ''));
$len  = mb_strlen($poem, 'UTF-8');
if ($len === 0)  json_out(['status' => 'error', 'message' => 'Vui lòng nhập câu thơ.'], 400);
if ($len > 800)  json_out(['status' => 'error', 'message' => 'Bài thơ quá dài (tối đa 800 ký tự).'], 400);

$seed = null;
if (isset($data['seed']) && trim((string)$data['seed']) !== '') {
    $s = trim((string)$data['seed']);
    if (!ctype_digit($s) || strlen($s) > 10) json_out(['status' => 'error', 'message' => 'Seed phải là số nguyên không âm.'], 400);
    $seed = (int)$s;
}

// Phong cách người dùng chọn ("" hoặc "auto" = để AI tự chọn theo bài thơ)
$style = trim((string)($data['style'] ?? ''));
if ($style === '' || $style === 'auto') {
    $style = null;
} elseif (!is_valid_style($style)) {
    json_out(['status' => 'error', 'message' => 'Phong cách không hợp lệ.'], 400);
}

$user_id = (int)$_SESSION['user_id'];
$limit   = daily_limit();
session_write_close();   // không giữ khóa phiên

if (!worker_alive($pdo)) {
    json_out(['status' => 'error', 'message' => 'AI server đang tắt hoặc đang khởi động. Hãy chạy ai_server.py (đợi vài giây sau khi chạy) rồi thử lại.'], 503);
}

try {
    // Khóa dòng của chính user này: hai yêu cầu đồng thời (nhiều tab) sẽ xếp hàng tại đây,
    // nhờ vậy kiểm tra "đang có ảnh chạy" và "hạn mức" bên dưới không bị lách.
    $pdo->beginTransaction();
    $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$user_id]);
    expire_stale_jobs($pdo);

    $st = $pdo->prepare("SELECT id FROM jobs WHERE user_id = ? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
    $st->execute([$user_id]);
    $active = $st->fetchColumn();
    if ($active) {
        $pdo->rollBack();
        json_out(['status' => 'error', 'message' => 'Bạn đang có một ảnh đang được tạo, vui lòng chờ xong.', 'job_id' => (int)$active], 429);
    }

    $used = used_today($pdo, $user_id);
    if ($limit > 0 && $used >= $limit) {
        $pdo->rollBack();
        json_out(['status' => 'error', 'message' => "Bạn đã dùng hết $limit lượt tạo ảnh hôm nay. Hãy quay lại vào ngày mai nhé!",
                  'quota' => ['used' => $used, 'limit' => $limit]], 429);
    }

    $pdo->prepare("INSERT INTO jobs (user_id, poem, seed, style) VALUES (?, ?, ?, ?)")->execute([$user_id, $poem, $seed, $style]);
    $job_id = (int)$pdo->lastInsertId();
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('THOVIET enqueue: ' . $e->getMessage());
    json_out(['status' => 'error', 'message' => 'Không xếp được yêu cầu vào hàng đợi. Bạn đã chạy lại schema.sql chưa?'], 500);
}

json_out(['status' => 'queued', 'job_id' => $job_id, 'quota' => ['used' => $used + 1, 'limit' => $limit]]);

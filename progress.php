<?php
// Trình duyệt hỏi "ảnh của tôi đang ở bước nào?" — PHP kiểm tra đăng nhập rồi hỏi AI server.
// Đây chỉ là thông tin phụ: lỗi/timeout thì trả "unknown" chứ không báo lỗi, để việc tạo ảnh không bị ảnh hưởng.
require_once __DIR__ . '/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['user_id'])) out(['status' => 'error', 'message' => 'Bạn chưa đăng nhập!'], 401);
session_write_close();   // không giữ khóa phiên trong lúc chờ AI server

$rid = (string)($_GET['rid'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $rid)) out(['status' => 'error', 'message' => 'Mã yêu cầu không hợp lệ.'], 400);

$unknown = ['status' => 'ok', 'stage' => 'unknown', 'step' => 0, 'total' => 0];
$token = (string)env_value('INTERNAL_TOKEN', '');
if (strlen($token) < 16) out($unknown);

$url = rtrim((string)env_value('AI_SERVER_URL', 'http://127.0.0.1:5000'), '/') . '/progress/' . $rid;
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER     => ['X-Internal-Token: ' . $token],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 2,
    CURLOPT_TIMEOUT        => 3,
]);
$body = curl_exec($ch);
$http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);

$res = ($body !== false && $http === 200) ? json_decode($body, true) : null;
if (!is_array($res) || !isset($res['stage'])) out($unknown);

out(['status' => 'ok', 'stage' => (string)$res['stage'], 'step' => (int)($res['step'] ?? 0), 'total' => (int)($res['total'] ?? 0)]);

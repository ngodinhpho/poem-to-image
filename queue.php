<?php
// Hàm dùng chung cho hàng đợi tạo ảnh (generate.php, job_status.php, job_cancel.php, create.php).

const WORKER_ALIVE_SEC = 20;   // worker báo nhịp tim mỗi ~5 giây; quá ngần này coi như đã tắt

function worker_alive(PDO $pdo): bool {
    try {
        $age = $pdo->query("SELECT TIMESTAMPDIFF(SECOND, last_seen, NOW()) FROM worker_status WHERE id = 1")->fetchColumn();
        return $age !== false && $age !== null && (int)$age < WORKER_ALIVE_SEC;
    } catch (Throwable $e) {
        return false;
    }
}

// Hạn mức tạo ảnh mỗi ngày: DAILY_LIMIT trong .env (mặc định 30; 0 = không giới hạn). Quản trị viên không bị giới hạn.
function daily_limit(): int {
    if (function_exists('is_admin') && is_admin()) return 0;
    return max(0, (int)env_value('DAILY_LIMIT', 30));
}

// Số ảnh đã yêu cầu hôm nay (theo giờ của máy chủ CSDL). Job lỗi không tính — lỗi do hệ thống, không phải do người dùng.
// NGOẠI LỆ: job bị chặn vì nội dung (mod_flag) vẫn tính, để không ai thử hàng loạt nội dung vi phạm mà không tốn lượt.
function used_today(PDO $pdo, int $user_id): int {
    foreach (["status <> 'error' OR mod_flag IS NOT NULL", "status <> 'error'"] as $cond) {   // điều kiện thứ 2: CSDL chưa chạy schema.sql mới
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM jobs WHERE user_id = ? AND created_at >= CURDATE() AND ($cond)");
            $st->execute([$user_id]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            continue;
        }
    }
    return 0;
}

// Dọn job treo: chờ quá 45 phút, hoặc chạy quá 60 phút (worker chết giữa chừng và chưa khởi động lại).
function expire_stale_jobs(PDO $pdo): void {
    $pdo->exec("UPDATE jobs SET status='error', stage='error', finished_at=NOW(), error_message='Quá thời gian chờ, vui lòng tạo lại.'
                WHERE (status = 'queued'  AND created_at < NOW() - INTERVAL 45 MINUTE)
                   OR (status = 'running' AND started_at < NOW() - INTERVAL 60 MINUTE)");
}

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Kiểm tra POST JSON + đăng nhập + CSRF; trả về mảng dữ liệu. Đã nhả khóa session sau khi kiểm tra.
function read_authed_json(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['status' => 'error', 'message' => 'Phương thức không hợp lệ.'], 405);
    if (!isset($_SESSION['user_id']))          json_out(['status' => 'error', 'message' => 'Bạn phải đăng nhập mới có thể tạo ảnh!'], 401);
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data))                      json_out(['status' => 'error', 'message' => 'Dữ liệu gửi lên không hợp lệ.'], 400);
    if (empty($_SESSION['csrf_token']) || !isset($data['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$data['csrf_token'])) {
        json_out(['status' => 'error', 'message' => 'Phiên làm việc không hợp lệ, vui lòng tải lại trang (F5).'], 403);
    }
    return $data;
}

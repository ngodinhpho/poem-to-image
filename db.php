<?php
require_once __DIR__ . '/config.php';

// Mặc định giống XAMPP (root, không mật khẩu). Muốn đổi, thêm DB_HOST/DB_NAME/DB_USER/DB_PASS vào .env.
$host   = env_value('DB_HOST', 'localhost');
$dbname = env_value('DB_NAME', 'thoviet_db');
$user   = env_value('DB_USER', 'root');
$pass   = env_value('DB_PASS', '');

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    error_log('THOVIET DB: ' . $e->getMessage());   // chi tiết lỗi chỉ ghi log, không in ra trình duyệt
    die("Lỗi kết nối CSDL. Hãy kiểm tra MySQL đang chạy và đã import schema.sql.");
}

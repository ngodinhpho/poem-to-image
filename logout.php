<?php
// Đăng xuất chỉ chấp nhận POST kèm CSRF: một trang lạ không thể ép người dùng đăng xuất bằng thẻ <img src="logout.php">.
require 'auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !empty($_SESSION['csrf_token'])
    && hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
    remember_forget($pdo);   // xóa cả cookie "ghi nhớ đăng nhập" để đăng xuất thật sự
    session_unset();
    session_destroy();
}
header("Location: index.php");
exit();

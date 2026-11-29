<?php
require 'auth.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Giới Thiệu</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <style>
        .terms-wrapper { flex-grow: 1; display: flex; justify-content: center; padding: 40px 20px; overflow: hidden; }
        .terms-container { width: 100%; max-width: 800px; background-color: var(--bg-panel); border: 1px solid var(--border-color); border-radius: 12px; padding: 40px; color: var(--text-muted); line-height: 1.8; overflow-y: auto; height: 100%; box-shadow: 0 10px 30px rgba(74,59,50,0.15); }
        .terms-container h1 { color: var(--text-main); font-size: 20px; text-align: center; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 1px; }
        .terms-container h3 { color: var(--text-main); font-size: 14px; margin-top: 25px; margin-bottom: 10px; }
        .terms-container p { margin-bottom: 15px; font-size: 14px; }
        .terms-container ul { margin-left: 20px; margin-bottom: 15px; font-size: 14px; }
        .terms-container li { margin-bottom: 8px; }
        .terms-container::-webkit-scrollbar { width: 8px; }
        .terms-container::-webkit-scrollbar-track { background: var(--bg-main); border-radius: 4px; }
        .terms-container::-webkit-scrollbar-thumb { background:  var(--text-muted); border-radius: 4px; }
        .terms-container::-webkit-scrollbar-thumb:hover { background: var(--primary-blue); }
    </style>
</head>
<body class="main-layout">

    <?php render_nav('about'); ?>

    <div class="terms-wrapper">
        <div class="terms-container">
            <h1>THOVIET - HỆ THỐNG SINH ẢNH TỪ THƠ</h1>

            <h3>Về Dự Án</h3>
            <p><strong>THOVIET (Thơ Việt)</strong> là một ứng dụng Web tích hợp Trí tuệ Nhân tạo (AI) giúp chuyển đổi các câu thơ, ca dao, tục ngữ hoặc mô tả tiếng Việt thành các tác phẩm nghệ thuật trực quan. Dự án được xây dựng với mục tiêu tôn vinh vẻ đẹp của văn học Việt Nam qua lăng kính công nghệ hiện đại.</p>

            <h3>Công Nghệ Sử Dụng</h3>
            <ul>
                <li><strong>Backend & Logic:</strong> PHP, MySQL (hàng đợi công việc), Python (worker chạy nền).</li>
                <li><strong>Giao diện (Frontend):</strong> HTML5, CSS3 (Dark Mode UI), JavaScript (AJAX).</li>
                <li><strong>LLM (Large Language Model):</strong> Google Gemini để đọc hiểu thơ tiếng Việt (ẩn dụ, đại từ, bối cảnh) và trích xuất cảnh vật, nhân vật, không khí dưới dạng dữ liệu có cấu trúc, từ đó hệ thống tự ghép thành câu lệnh (Prompt) tiếng Anh.</li>
                <li><strong>Image Generation:</strong> Stable Diffusion (DreamShaper) để tổng hợp hình ảnh.</li>
                <li><strong>Post-Processing:</strong> Chỉ khi bài thơ có nhân vật, hệ thống phát hiện khuôn mặt (OpenCV) và vẽ lại từng khuôn mặt bằng Stable Diffusion img2img để mặt rõ nét hơn; Real-ESRGAN (tùy chọn) phóng to ảnh 2 lần.</li>
            </ul>

            <h3>Tác Giả & Hướng Dẫn</h3>
            <p>Dự án được thực hiện bởi sinh viên chuyên ngành Công nghệ Thông tin. Mọi chức năng, giao diện và luồng xử lý AI đều được thiết kế và tinh chỉnh để mang lại trải nghiệm tối ưu nhất.</p>

            <div style="text-align: center; margin-top: 40px;">
                <a href="create.php" class="btn-small" style="text-decoration: none; display: inline-block;">Trải nghiệm ngay</a>
            </div>
        </div>
    </div>

    <?php render_footer('about'); ?>
</body>
</html>
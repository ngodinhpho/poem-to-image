<?php
require 'auth.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Điều khoản dịch vụ</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <style>
        .terms-wrapper {
            flex-grow: 1;
            display: flex;
            justify-content: center;
            padding: 40px 20px;
            overflow: hidden;
        }
        .terms-container {
            width: 100%;
            max-width: 800px;
            background-color: var(--bg-panel);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 40px;
            color: var(--text-muted);
            line-height: 1.8;
            overflow-y: auto; /* Tạo thanh cuộn nếu chữ quá dài */
            height: 100%;
            box-shadow: 0 10px 30px rgba(74,59,50,0.15);
        }
        .terms-container h1 {
            color: var(--text-main);
            font-size: 20px;
            text-align: center;
            margin-bottom: 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .terms-container .last-update {
            text-align: center;
            font-size: 13px;
            margin-bottom: 30px;
            color: #64748b;
        }
        .terms-container h3 {
            color: #e2e8f0;
            font-size: 14px;
            margin-top: 25px;
            margin-bottom: 10px;
        }
        .terms-container p {
            margin-bottom: 15px;
            font-size: 14px;
        }
        .terms-container ul {
            margin-left: 20px;
            margin-bottom: 15px;
            font-size: 14px;
        }
        .terms-container li {
            margin-bottom: 8px;
        }
        
        /* Tùy chỉnh thanh cuộn cho đẹp */
        .terms-container::-webkit-scrollbar { width: 8px; }
        .terms-container::-webkit-scrollbar-track { background: var(--bg-main); border-radius: 4px; }
        .terms-container::-webkit-scrollbar-thumb { background: #4a5568; border-radius: 4px; }
        .terms-container::-webkit-scrollbar-thumb:hover { background: var(--primary-blue); }
    </style>
</head>
<body class="main-layout">

    <?php render_nav(''); ?>

    <div class="terms-wrapper">
        <div class="terms-container">
            <h1>Điều Khoản Dịch Vụ</h1>
            <div class="last-update">Cập nhật lần cuối: Tháng 6/2026</div>

            <p>Chào mừng bạn đến với <strong>THOVIET - Image Generation Hub</strong>. Khi bạn đăng ký tài khoản và sử dụng dịch vụ tạo ảnh AI của chúng tôi, bạn đồng ý tuân thủ các điều khoản dưới đây. Vui lòng đọc kỹ để đảm bảo trải nghiệm tốt nhất.</p>

            <h3>1. Tài Khoản Của Bạn</h3>
            <ul>
                <li>Bạn phải cung cấp địa chỉ email hợp lệ và tự chịu trách nhiệm bảo mật mật khẩu tài khoản của mình.</li>
                <li>Mọi hoạt động tạo ảnh (Generate) diễn ra dưới tài khoản của bạn sẽ do bạn hoàn toàn chịu trách nhiệm.</li>
                <li>Khi hệ thống bật xác minh email, bạn cần bấm liên kết trong email gửi tới địa chỉ đã đăng ký để kích hoạt tài khoản. Tài khoản không được xác minh sau vài ngày sẽ bị xóa.</li>
            </ul>

            <h3>2. Quy Định Tạo Nội Dung (Prompt)</h3>
            <p>Hệ thống AI của THOVIET là công cụ sáng tạo nghệ thuật. Bạn <strong>KHÔNG ĐƯỢC PHÉP</strong> sử dụng dịch vụ để tạo ra các hình ảnh có nội dung:</p>
            <ul>
                <li>Bạo lực, máu me, hoặc kích động thù địch.</li>
                <li>Đồi trụy, phản cảm, hoặc quấy rối tình dục.</li>
                <li>Bôi nhọ danh dự, nhân phẩm của cá nhân hoặc tổ chức.</li>
                <li>Vi phạm pháp luật và các tiêu chuẩn đạo đức xã hội.</li>
            </ul>

            <h3>2a. Kiểm Duyệt và Báo Cáo Vi Phạm</h3>
            <ul>
                <li>Hệ thống tự động kiểm tra bài thơ trước khi vẽ và kiểm tra bức ảnh sau khi vẽ. Nội dung không phù hợp sẽ bị từ chối, không được lưu, và vẫn <strong>tính vào hạn mức</strong> tạo ảnh trong ngày.</li>
                <li>Các lần bị từ chối được ghi lại để quản trị viên xem xét. Cố tình gửi nội dung vi phạm nhiều lần có thể dẫn tới khóa tài khoản.</li>
                <li>Ảnh ở trang Cộng đồng có thể bị bất kỳ thành viên nào <strong>báo cáo</strong>. Ảnh nhận nhiều báo cáo sẽ tạm thời bị gỡ khỏi Cộng đồng và liên kết chia sẻ cho đến khi quản trị viên xem xét; ảnh vi phạm có thể bị xóa. Chủ ảnh vẫn giữ ảnh trong Thư viện cá nhân nếu ảnh chỉ bị gỡ.</li>
                <li>Việc báo cáo sai sự thật hoặc báo cáo hàng loạt nhằm quấy rối người khác cũng là vi phạm.</li>
            </ul>

            <h3>3. Bản Quyền & Sở Hữu Trí Tuệ</h3>
            <ul>
                <li>Bạn có quyền tải xuống, lưu trữ và sử dụng các bức ảnh do chính bạn tạo ra (Generations) trên nền tảng THOVIET cho mục đích cá nhân.</li>
                <li>Chúng tôi không chịu trách nhiệm pháp lý nếu các đoạn mô tả (Prompt) của bạn cố tình vi phạm bản quyền thương hiệu, nhân vật hoặc tài sản trí tuệ của bên thứ ba.</li>
            </ul>

            <h3>4. Giới Hạn Trách Nhiệm</h3>
            <p>Do bản chất của Trí tuệ nhân tạo (AI), các hình ảnh được tạo ra có thể không hoàn hảo 100%, có chi tiết vô lý hoặc không đúng hoàn toàn với mô tả. THOVIET không chịu trách nhiệm bồi thường cho bất kỳ tổn thất nào phát sinh từ việc sử dụng các hình ảnh này.</p>

            <h3>5. Khóa Tài Khoản</h3>
            <p>Ban quản trị THOVIET có quyền đình chỉ hoặc xóa vĩnh viễn tài khoản của bạn mà không cần báo trước nếu phát hiện bạn vi phạm nghiêm trọng các điều khoản trên, đặc biệt là việc lạm dụng hệ thống để tạo nội dung độc hại.</p>

            <p style="margin-top: 30px; text-align: center; color: var(--primary-blue); font-weight: 600;">
                Cảm ơn bạn đã đồng hành và sáng tạo cùng THOVIET!
            </p>
        </div>
    </div>

    <?php render_footer('terms'); ?>
</body>
</html>
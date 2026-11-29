<?php
require 'auth.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Hướng Dẫn</title>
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
        .terms-container::-webkit-scrollbar-thumb { background: #4a5568; border-radius: 4px; }
        .terms-container::-webkit-scrollbar-thumb:hover { background: var(--primary-blue); }
        
        .tip-box { background: rgba(205,133,63,0.1); border-left: 4px solid var(--primary-blue); padding: 15px; border-radius: 4px; margin-bottom: 20px; }
        .tip-box strong { color: var(--primary-blue); }
    </style>
</head>
<body class="main-layout">

    <?php render_nav('guide'); ?>

    <div class="terms-wrapper">
        <div class="terms-container">
            <h1>Hướng Dẫn Sử Dụng AI</h1>
            <div style="text-align: center; color: #64748b; margin-bottom: 30px; font-size: 14px;">Bí quyết tạo ra những bức ảnh nghệ thuật xuất sắc nhất</div>

            <p>Hệ thống THOVIET dùng mô hình ngôn ngữ lớn để <strong>đọc hiểu bài thơ tiếng Việt</strong> (kể cả ẩn dụ), chọn phong cách vẽ phù hợp, rồi vẽ thành tranh. Dưới đây là cách tận dụng tối đa.</p>

            <div class="tip-box">
                <strong>💡 Mẹo nhỏ:</strong> Chưa biết nhập gì? Bấm một trong các nút <em>Thử nhanh</em> phía trên ô nhập thơ để điền sẵn một bài ca dao hoặc thơ cổ.
            </div>

            <h3>1. Nhập nguyên bản câu thơ</h3>
            <p>Bạn không cần dịch sang tiếng Anh hay nghĩ từ khóa. Hãy nhập trực tiếp câu thơ tiếng Việt vào ô trống; mỗi câu một dòng càng tốt.</p>
            <ul>
                <li><em>Ví dụ tốt:</em> "Cày đồng đang buổi ban trưa / Mồ hôi thánh thót như mưa ruộng cày"</li>
                <li><em>Ví dụ tốt:</em> "Công cha như núi Thái Sơn" (AI hiểu đây là ẩn dụ nên sẽ vẽ ngọn núi, không vẽ người cha)</li>
            </ul>
            <p>Nếu câu thơ quá trừu tượng, bạn có thể viết thêm một câu mô tả ngắn ngay bên dưới để AI dễ hình dung bối cảnh, ví dụ: "Hình ảnh một cô gái Việt Nam mặc áo dài trắng đứng giữa đồng hoa."</p>

            <h3>2. Chọn phong cách</h3>
            <p>Ô <strong>Phong cách</strong> mặc định là <em>Tự động</em>: AI tự chọn theo nội dung bài thơ. Muốn đổi cách vẽ, hãy chọn một trong sáu phong cách: tranh dân gian, màu nước lãng mạn, phong cảnh màu nước, tranh lịch sử hùng tráng, tranh lụa cổ điển, màu nước hiện đại. Cùng một bài thơ ở các phong cách khác nhau sẽ cho cảm giác rất khác nhau.</p>

            <h3>3. Seed: giữ nguyên bố cục, đổi chi tiết</h3>
            <ul>
                <li>Để trống ô <strong>Seed</strong>: mỗi lần tạo ra một ảnh khác nhau.</li>
                <li>Nhập một con số: cùng thơ + cùng phong cách + cùng seed cho bố cục gần giống nhau. Hữu ích khi bạn thích bố cục của một ảnh và chỉ muốn đổi phong cách hoặc chỉnh vài chữ trong thơ.</li>
                <li>Bấm nút <strong>ⓘ</strong> dưới ảnh rồi chọn <em>Dùng bài thơ, phong cách và seed này để tạo lại</em> để đưa mọi thứ về ô nhập chỉ bằng một cú bấm.</li>
            </ul>

            <h3>4. Theo dõi tiến trình và hàng đợi</h3>
            <p>Khi bấm <strong>TẠO ẢNH</strong>, yêu cầu của bạn được xếp vào hàng đợi và hệ thống hiện từng giai đoạn: chờ đến lượt (kèm số yêu cầu phía trước), đọc hiểu bài thơ, vẽ ảnh (bước n/tổng), chỉnh khuôn mặt, hoàn thiện.</p>
            <ul>
                <li>Bạn có thể <strong>đóng tab hoặc tải lại trang</strong>: ảnh vẫn được tạo và lưu, mở lại trang là thấy tiến trình tiếp tục.</li>
                <li>Khi còn đang chờ đến lượt, bạn có thể bấm <strong>Hủy yêu cầu</strong>. Ảnh đã bắt đầu vẽ thì không hủy được.</li>
                <li>Mỗi người chỉ có một ảnh đang chạy cùng lúc và có <strong>hạn mức số ảnh mỗi ngày</strong> (hiện ngay dưới nút TẠO ẢNH). Lỗi do hệ thống và yêu cầu bạn tự hủy không bị tính.</li>
            </ul>

            <h3>5. Các nút dưới ảnh</h3>
            <ul>
                <li><strong>♥ Yêu thích:</strong> lưu ảnh vào tab Yêu thích của Thư Viện.</li>
                <li><strong>👍 / 👎 Đánh giá:</strong> cho biết ảnh có đúng ý thơ không; đây là dữ liệu quý giúp cải thiện hệ thống. Bấm lại để bỏ đánh giá.</li>
                <li><strong>🔄 Tạo lại:</strong> vẽ lại bài thơ đó ra một ảnh khác (seed mới).</li>
                <li><strong>ⓘ Chi tiết:</strong> xem AI đã hiểu bài thơ thế nào, prompt đã gửi và seed.</li>
            </ul>

            <h3>6. Thư Viện</h3>
            <ul>
                <li><strong>Tìm kiếm</strong> theo nội dung thơ, lọc theo thể loại, sắp xếp mới nhất/cũ nhất. Tab <em>Yêu thích</em> chỉ hiện ảnh bạn đã thả tim.</li>
                <li>Bấm vào ảnh để mở <strong>hộp chi tiết</strong>: ảnh lớn, bài thơ, cách AI hiểu, prompt, seed, thời gian tạo.</li>
                <li>Mỗi thẻ có nút <em>Dùng lại bài thơ này</em> (đưa thơ về trang Tạo Ảnh), tải xuống và xóa.</li>
            </ul>

            <h3>7. Chia sẻ và Cộng đồng</h3>
            <ul>
                <li>Trong hộp chi tiết, bật <strong>Chia sẻ qua liên kết</strong> để lấy đường dẫn công khai: ai có liên kết đều xem được ảnh và bài thơ (không thấy prompt hay seed).</li>
                <li>Tắt chia sẻ thì liên kết cũ <strong>chết ngay</strong>; bật lại sẽ ra liên kết mới.</li>
                <li>Chọn thêm <strong>Hiện trong trang Cộng đồng</strong> nếu muốn mọi người cùng xem; khi đó tên đăng nhập của bạn sẽ hiển thị bên cạnh ảnh.</li>
                <li>Ở trang Cộng đồng, thành viên đã đăng nhập có thể bấm <strong>Thích</strong> hoặc <strong>Không thích</strong> (mỗi người một phiếu cho mỗi ảnh, bấm lại để bỏ phiếu; không bình chọn được ảnh của chính mình) và <strong>Báo cáo</strong> ảnh vi phạm chính sách. Có thể sắp xếp theo <em>Mới nhất</em> hoặc <em>Được thích nhiều</em>.</li>
                <li>Ảnh bị nhiều người báo cáo sẽ tạm bị gỡ khỏi Cộng đồng chờ quản trị viên xem; bạn vẫn thấy ảnh trong Thư viện của mình.</li>
            </ul>

            <h3>8. Tài khoản</h3>
            <p>Bấm vào <strong>Chào, tên bạn</strong> trên thanh menu để xem thống kê cá nhân, đổi mật khẩu hoặc xóa tài khoản (xóa luôn toàn bộ ảnh). Nếu quên mật khẩu, bấm <strong>Quên mật khẩu?</strong> ở trang đăng nhập để nhận liên kết đặt lại qua email (có hiệu lực 30 phút). Nếu hệ thống chưa bật gửi email, hãy liên hệ quản trị viên để được cấp mật khẩu tạm. Khi đăng ký, bạn có thể được yêu cầu bấm liên kết trong email xác minh (nhớ kiểm tra cả thư mục Spam) trước khi đăng nhập lần đầu.</p>

            <h3>9. Những điều nên tránh</h3>
            <ul>
                <li><strong>Không nhập quá ngắn:</strong> một từ như "Buồn" hoặc "Khóc" khiến AI thiếu dữ liệu để vẽ cảnh vật xung quanh.</li>
                <li><strong>Âm thanh, mùi hương:</strong> AI chỉ vẽ được hình ảnh. Thay vì "Tiếng chim hót ríu rít", hãy nhập "Một chú chim nhỏ đậu trên cành tre".</li>
                <li><strong>Không nhập quá dài:</strong> tối đa 800 ký tự mỗi lần.</li>
                <li><strong>Nội dung không phù hợp:</strong> thơ có nội dung khiêu dâm, bạo lực máu me, thù ghét... sẽ bị hệ thống từ chối và vẫn tính vào hạn mức trong ngày. Thơ buồn, thơ chiến tranh, tình yêu thì bình thường, không bị chặn.</li>
            </ul>

            <div style="text-align: center; margin-top: 40px;">
                <a href="create.php" class="btn-small" style="text-decoration: none; display: inline-block;">Thử nhập thơ ngay</a>
            </div>
        </div>
    </div>

    <?php render_footer('guide'); ?>
</body>
</html>
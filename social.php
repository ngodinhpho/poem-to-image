<?php
// Hàm dùng chung cho Cộng đồng: lý do báo cáo, ngưỡng tự gỡ, dọn dữ liệu khi xóa ảnh.

// Lý do báo cáo (khóa => nhãn hiển thị). Khóa lưu vào image_reports.reason.
const REPORT_REASONS = [
    'sexual'  => 'Nội dung khiêu dâm, phản cảm',
    'violence'=> 'Bạo lực, máu me, kinh dị',
    'hate'    => 'Thù ghét, xúc phạm cá nhân hoặc nhóm người',
    'illegal' => 'Cổ vũ hành vi trái pháp luật',
    'spam'    => 'Spam, quảng cáo',
    'other'   => 'Lý do khác',
];

// Số người KHÁC NHAU báo cáo thì ảnh tự động bị gỡ khỏi Cộng đồng chờ quản trị viên xem (0 = không tự gỡ).
function report_autohide_threshold(): int {
    return max(0, (int)env_value('REPORT_AUTOHIDE', 3));
}

// Xóa phiếu bình chọn + báo cáo của các ảnh sắp bị xóa. Bảng không có FOREIGN KEY nên phải dọn thủ công.
// Gọi TRONG cùng giao dịch với lệnh DELETE FROM images.
function purge_image_social(PDO $pdo, array $image_ids): void {
    $image_ids = array_values(array_filter(array_map('intval', $image_ids), fn($i) => $i > 0));
    if (!$image_ids) return;
    $in = implode(',', array_fill(0, count($image_ids), '?'));
    foreach (['image_votes', 'image_reports'] as $tbl) {
        $pdo->prepare("DELETE FROM $tbl WHERE image_id IN ($in)")->execute($image_ids);
    }
}

// Ảnh công khai (hiện được ở Cộng đồng): bật chia sẻ + chọn công khai + chưa bị gỡ.
const PUBLIC_IMAGE_COND = "i.is_public = 1 AND i.share_token IS NOT NULL AND i.hidden_at IS NULL";

// Tên nhóm kiểm duyệt (khớp CATEGORY_LABELS trong moderation.py) — dùng ở trang quản trị.
const MOD_LABELS = [
    'sexual' => 'Khiêu dâm', 'minors' => 'Trẻ em', 'violence' => 'Bạo lực', 'hate' => 'Thù ghét',
    'self_harm' => 'Tự làm hại', 'illegal' => 'Trái pháp luật', 'other' => 'Khác', 'nsfw' => 'Ảnh không phù hợp',
];

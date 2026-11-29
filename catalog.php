<?php
// Danh mục phong cách vẽ — PHẢI khớp các khóa trong STYLES của prompt_engine.py.
// Dùng chung cho: ô chọn phong cách (create.php), bộ lọc thư viện (gallery.php), thống kê (admin.php).
const STYLE_CATALOG = [
    //  khóa                 [tên thể loại ngắn,   mô tả phong cách (hiện trong ô chọn)]
    'ca_dao'            => ['Ca dao',            'tranh dân gian, màu nước ấm'],
    'tinh_yeu'          => ['Tình yêu',          'màu nước lãng mạn, tông pastel'],
    'thien_nhien'       => ['Thiên nhiên',       'phong cảnh màu nước, ánh sáng dịu'],
    'yeu_nuoc'          => ['Yêu nước',          'tranh lịch sử hùng tráng'],
    'co_dien'           => ['Cổ điển',           'tranh lụa Việt Nam cổ điển'],
    'hien_dai_tru_tinh' => ['Hiện đại trữ tình', 'màu nước hiện đại, trữ tình'],
];

// khóa => tên ngắn ("Ca dao")
function genre_labels(): array {
    return array_map(fn($v) => $v[0], STYLE_CATALOG);
}

// khóa => "Ca dao" (chỉ tên thể loại, không kèm mô tả)
function style_options(): array {
    return array_map(fn($v) => $v[0], STYLE_CATALOG);
}

function is_valid_style(string $key): bool {
    return isset(STYLE_CATALOG[$key]);
}

// Thơ mẫu để bấm là điền vào ô nhập (ca dao dân gian và thơ của tác giả đã hết thời hạn bản quyền).
function sample_poems(): array {
    return [
        ['Công cha như núi',  "Công cha như núi Thái Sơn\nNghĩa mẹ như nước trong nguồn chảy ra"],
        ['Con cò',            "Con cò mà đi ăn đêm\nĐậu phải cành mềm lộn cổ xuống ao"],
        ['Qua đèo Ngang',     "Bước tới đèo Ngang bóng xế tà\nCỏ cây chen đá, lá chen hoa"],
        ['Thu điếu',          "Ao thu lạnh lẽo nước trong veo\nMột chiếc thuyền câu bé tẻo teo"],
        ['Thân em',           "Thân em như tấm lụa đào\nPhất phơ giữa chợ biết vào tay ai"],
        ['Hoa sen',           "Trong đầm gì đẹp bằng sen\nLá xanh bông trắng lại chen nhị vàng"],
    ];
}

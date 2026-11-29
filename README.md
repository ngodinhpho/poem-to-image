# THOVIET — Hệ thống sinh ảnh từ thơ Việt Nam

Người dùng nhập một bài thơ/ca dao → Gemini đọc hiểu → Stable Diffusion vẽ tranh.

## Kiến trúc

```
Trình duyệt ──► generate.php ──► bảng `jobs` (xếp hàng, trả lời ngay)         ◄── job_status.php ◄── trình duyệt hỏi mỗi giây
                                      │
                                      ▼  worker lấy job cũ nhất
                               ai_server.py  (chạy nền, KHÔNG có cổng mạng)
                                 1. prompt_engine.py: thơ → Gemini → JSON → prompt (≤ 75 token)
                                 2. Stable Diffusion (DreamShaper 8) vẽ ảnh
                                    (Gemini cũng gắn cờ thơ không phù hợp → dừng, không vẽ)
                                 3. Bộ lọc ảnh an toàn (CPU); có người trong thơ → sửa mặt;  (tùy chọn) phóng to 2x, chấm điểm CLIP
                                 4. Ghi ảnh vào bảng `images`, job = done
                               start_ai_server.py giữ ai_server.py luôn sống, chờ MySQL, tự sao lưu CSDL
```

Vì sao dùng **hàng đợi trong CSDL** thay vì gọi thẳng AI server:

- Bấm "Tạo ảnh" rồi đóng tab hay mất mạng, ảnh vẫn được tạo và lưu; tải lại trang sẽ tự nối lại tiến trình.
- Hiện được vị trí trong hàng đợi, thanh tiến trình thật (bước n/24) và biết khi AI server đang tắt.
- Mọi lần tạo (kể cả lỗi) đều có dấu vết trong CSDL → làm số liệu thống kê/đánh giá.
- Không còn cổng mạng (5000) và token nội bộ nào để bảo vệ: PHP và Python chỉ nói chuyện qua CSDL.

Trạng thái một job: `queued → running → done | error`.
Worker báo "còn sống" mỗi 5 giây (bảng `worker_status`); quá 20 giây không báo thì web coi AI server đã tắt.

| File | Vai trò |
|---|---|
| `ai_server.py` | Worker: nạp model, lấy job từ hàng đợi, vẽ ảnh |
| `prompt_engine.py` | Gọi Gemini (1 lần/bài thơ), chuẩn hóa JSON, ghép prompt trong ngân sách 75 token. Không cần GPU |
| `moderation.py` | Kiểm duyệt: lỗi `ModerationBlock`, bộ lọc ảnh (Safety Checker, chạy CPU), ghi `moderation_log`. Không cần GPU |
| `start_ai_server.py` | Trình giám sát: chờ MySQL, chạy + tự khởi động lại `ai_server.py`, tự sao lưu CSDL, ghi `logs/` |
| `backup_db.py` | Sao lưu/khôi phục CSDL bằng `mysqldump` (+ tùy chọn nén thư mục ảnh) |
| `start_ai_server.bat`, `install_autostart.bat`, `uninstall_autostart.bat`, `stop_ai_server.bat` | Windows: chạy giám sát, cài/gỡ tự khởi động khi đăng nhập, dừng êm |
| `jobdb.py` | Kết nối MySQL cho phía Python |
| `clip_eval.py` | Đo độ khớp ảnh–thơ bằng CLIP (chạy tay hoặc `ENABLE_CLIP=1`) |
| `benchmark.py`, `benchmark_poems.json` | Sinh ảnh cho bộ 15 bài thơ cố định để so sánh cấu hình/phiên bản |
| `index.php` | **Trang chủ** giới thiệu hệ thống (trang tạo ảnh nay là `create.php`) |
| `create.php` | Trang tạo ảnh từ thơ |
| `generate.php` | Xếp job vào hàng đợi (kiểm tra đăng nhập, CSRF, hạn mức, mỗi người 1 job) |
| `job_status.php`, `job_cancel.php` | Hỏi tiến độ / hủy job đang chờ |
| `queue.php` | Hàm dùng chung cho hàng đợi |
| `image_action.php` | Yêu thích ♥ và chấm 👍/👎 |
| `auth.php`, `security.php` | Phiên đăng nhập + "Ghi nhớ đăng nhập"; chống dò mật khẩu |
| `nav.php` | Thanh menu **dùng chung** cho mọi trang (gọi `render_nav('gallery')`), gồm nút Đăng xuất bằng POST |
| `catalog.php` | Danh mục 6 phong cách + thơ mẫu, dùng chung cho ô chọn, bộ lọc thư viện, thống kê |
| `account.php` | Tài khoản: thống kê cá nhân, đổi mật khẩu (có email báo), xóa tài khoản |
| `forgot.php`, `reset_password.php` | Quên mật khẩu: nhập email → nhận liên kết (30 phút) → đặt mật khẩu mới. Chưa có SMTP thì `forgot.php` hướng dẫn nhờ quản trị viên |
| `share.php`, `community.php` | Trang xem ảnh công khai qua liên kết; thư viện cộng đồng (chỉ ảnh chủ động chia sẻ), có Thích/Không thích/Báo cáo |
| `community_action.php`, `social.php`, `social_ui.php` | API bình chọn + báo cáo; hằng số/hàm dùng chung; giao diện nút và hộp báo cáo |
| `mailer.php`, `verify_notice.php`, `verify_email.php` | Gửi email qua SMTP (PHP thuần, không cần Composer), luồng xác minh email, và hàm đặt lại mật khẩu |
| `admin.php`, `admin_export.php` | Thống kê, **xử lý báo cáo vi phạm**, **nhật ký kiểm duyệt**, xác minh email thủ công; xuất CSV (chỉ quản trị viên) |
| `schema.sql` | Tạo/nâng cấp CSDL |
| `tests/` | Unit test cho `prompt_engine` và `clip_eval` |

## Cài đặt

1. **XAMPP**: đặt thư mục này vào `htdocs/`, bật Apache + MySQL. PHP ≥ 7.4 với `pdo_mysql`.
2. **CSDL**: phpMyAdmin → Import → `schema.sql`. (Chạy lại nhiều lần được, dùng cho cả lần cài đầu lẫn khi nâng cấp.)
3. **Cấu hình**: copy `.env.example` → `.env`, điền `GEMINI_API_KEYS`. Mặc định Gemini thử **`gemini-3.1-flash-lite` trước**, hỏng hoặc hết quota mới sang `gemini-3.6-flash` (đổi bằng `GEMINI_MODELS` trong `.env`).
4. **Python 3.10+**: cài PyTorch theo https://pytorch.org (đúng bản CUDA), rồi `pip install -r requirements.txt`.
5. **Chạy**: `python ai_server.py` (lần đầu tải model ~2 GB **và** bộ lọc an toàn ~1 GB; đợi dòng "Worker sẵn sàng"), mở `http://localhost/<tên-thư-mục>/`. Muốn chạy tự động thì xem mục *Tự khởi động & sao lưu* bên dưới.

Dừng worker bằng Ctrl+C (web sẽ báo "AI server đang tắt" ngay). Chỉ chạy **một** worker một lúc; chạy thêm sẽ bị từ chối.

## Nâng cấp từ bản trước

1. Chép đè các file mới, **giữ nguyên** `.env`, thư mục `outputs/` và môi trường Python.
2. `pip install -r requirements.txt` (thêm `pymysql`; Flask không còn cần). Dòng `INTERNAL_TOKEN`, `AI_SERVER_URL` trong `.env` cũ không còn dùng, xóa hay để đều được.
3. phpMyAdmin → Import lại `schema.sql` (thêm bảng `jobs`, `worker_status`, `login_attempts`, `image_votes`, `image_reports`, `email_tokens`, `moderation_log` và các cột mới; không mất dữ liệu; **tài khoản cũ được coi là đã xác minh email**).
4. Tắt rồi chạy lại `python ai_server.py` (lần đầu sẽ tải bộ lọc an toàn).
5. **Trang tạo ảnh đã đổi từ `index.php` sang `create.php`**; `index.php` giờ là trang chủ giới thiệu. Nếu bạn có đường dẫn/dấu trang cũ tới `index.php` thì chúng sẽ mở trang chủ.

Ảnh cũ (lưu đường dẫn đầy đủ) và ảnh mới (lưu `outputs/…`) hiển thị/xóa bình thường cùng nhau.

## Chức năng cho người dùng

- **Thơ mẫu**: hàng nút "Thử nhanh" điền sẵn một bài ca dao/thơ cổ.
- **Chọn phong cách**: *Tự động* (AI chọn theo bài thơ) hoặc ép một trong 6 phong cách (tranh dân gian, màu nước lãng mạn, phong cảnh màu nước, tranh lịch sử, tranh lụa cổ điển, màu nước hiện đại). Phần nội dung cảnh giữ nguyên, chỉ đổi cách vẽ.
- **Seed**: để trống = mỗi lần một ảnh khác; nhập số để giữ bố cục. Nút ⓘ → "Dùng bài thơ, phong cách và seed này" đưa cả ba về ô nhập; thư viện có liên kết tương tự.
- **Tạo ảnh** với thanh tiến trình thật: đang chờ đến lượt (kèm số người phía trước) → đọc thơ → vẽ (bước n/24) → chỉnh mặt → hoàn thiện. Có nút **Hủy** khi còn đang chờ.
- Dưới ảnh: ♥ yêu thích, 👍/👎 đánh giá, 🔄 tạo lại từ bài thơ đó (ra ảnh khác), ⓘ xem cách AI hiểu bài thơ.
- **Hạn mức** mỗi ngày (`DAILY_LIMIT`, mặc định 30; lỗi hệ thống và job tự hủy không bị tính; quản trị viên không bị giới hạn).
- **Trang chủ** (`index.php`): giới thiệu ngắn hệ thống, cách hoạt động, sáu phong cách, vài tác phẩm nổi bật của cộng đồng.
- **Cộng đồng**: thẻ ảnh cao bằng nhau (khung thơ cố định 3 dòng nên tên tác giả và nút luôn thẳng hàng), sắp xếp *Mới nhất* / *Được thích nhiều*, **Thích / Không thích** (mỗi người một phiếu cho mỗi ảnh, bấm lại để bỏ; không bình chọn ảnh của mình) và **Báo cáo** vi phạm (chọn lý do + ghi chú). Chưa đăng nhập thì xem được, bấm nút sẽ được mời đăng nhập. Lưu ý: 👍/👎 trong Thư viện là **tự chấm ảnh của chính bạn** để đánh giá chất lượng AI, tách biệt với Thích/Không thích của người xem.
- **Thư viện**: 20 ảnh/trang; tab *Tất cả* / *Yêu thích*; **tìm theo nội dung thơ** (gõ không dấu vẫn tìm được nếu CSDL dùng collation không phân biệt dấu, mặc định của MariaDB), lọc theo thể loại, sắp xếp mới/cũ; bấm ảnh để mở **hộp chi tiết** (ảnh lớn, bài thơ, cách AI hiểu, prompt, seed, thời gian tạo, điểm CLIP).
- **Chia sẻ**: trong hộp chi tiết, bật *Chia sẻ qua liên kết* để lấy đường dẫn công khai (khách xem được ảnh + bài thơ, **không** thấy prompt/seed/tên bạn). Tắt chia sẻ thì liên kết cũ chết ngay, bật lại ra liên kết mới. Tùy chọn *Hiện trong trang Cộng đồng* (kèm tên đăng nhập).
- **Tài khoản** (bấm "Chào, tên bạn"): thống kê cá nhân, đổi mật khẩu (hủy mọi "ghi nhớ đăng nhập"), xóa tài khoản (xóa luôn ảnh, file và liên kết chia sẻ).
- **Quên mật khẩu**: hệ thống chưa gửi được email, nên quản trị viên đặt lại giúp (xem bên dưới).
- **Giao diện điện thoại / máy tính bảng**: menu xuống hàng, trang xếp một cột, cuộn cả trang (3 mốc: 1280 / 1000 / 600 px).
- **Ghi nhớ đăng nhập** 30 ngày.

## Quản trị và thống kê

Cấp quyền cho tài khoản của bạn (sau khi đã đăng ký) trong phpMyAdmin → tab SQL:

```sql
UPDATE users SET is_admin = 1 WHERE username = 'ten_cua_ban';
```

Menu **Thống Kê** sẽ xuất hiện (không cần đăng xuất). Trang gồm: tình trạng AI server (thiết bị, model, hàng đợi), số người dùng/ảnh, tỉ lệ lỗi, thời gian tạo và chờ trung bình, **mức hài lòng (👍/👎)**, số ảnh theo ngày, **chất lượng theo từng thể loại**, và các lỗi gần đây. Cuối trang có bảng **Người dùng** với nút **Đặt lại mật khẩu**: hệ thống tạo mật khẩu tạm 12 ký tự, chỉ hiện *một lần* cho quản trị viên (gửi riêng cho người dùng, nhắc họ đổi ngay ở trang Tài khoản); việc này cũng hủy "ghi nhớ đăng nhập" và mở khóa nếu họ đang bị khóa vì nhập sai.

Nút **Tải dữ liệu đánh giá (CSV)** xuất toàn bộ ảnh kèm thể loại, seed, điểm 👍/👎, điểm CLIP để phân tích bằng Excel/SPSS.

## Đánh giá chất lượng bằng CLIP (cho phần thực nghiệm)

Hai điểm cho mỗi ảnh (độ tương đồng cosine): `clip_poem` (ảnh ↔ **bài thơ tiếng Việt**, CLIP đa ngôn ngữ) và `clip_prompt` (ảnh ↔ prompt tiếng Anh).

```
pip install sentence-transformers          # lần đầu tải ~1 GB, chạy trên CPU nên không tranh VRAM
python clip_eval.py db                     # chấm các ảnh trong CSDL chưa có điểm
```

Hoặc đặt `ENABLE_CLIP=1` trong `.env` để worker tự chấm sau mỗi ảnh.

> ⚠ Điểm CLIP **không có ý nghĩa tuyệt đối** (thường 0.15–0.35). Chỉ dùng để **so sánh tương đối** giữa các cấu hình trên **cùng một bộ thơ**, lấy trung bình nhiều bài, và nên đối chiếu với đánh giá 👍/👎 của người dùng.

**So sánh trước/sau cải tiến** (ví dụ đổi `SD_STEPS`, `SD_GUIDANCE`, style, bật/tắt sửa mặt):

```
python benchmark.py --label moi --out bench_moi --cache cache.json     # tắt ai_server.py trước khi chạy
(đổi cấu hình)
python benchmark.py --label cu  --out bench_cu  --cache cache.json     # dùng chung cache để giữ nguyên cách Gemini hiểu thơ
python clip_eval.py folder --manifest bench_moi/manifest.csv --out moi.csv
python clip_eval.py folder --manifest bench_cu/manifest.csv  --out cu.csv
```

Mỗi bài dùng seed cố định (`--seed-base`), nên chỉ phần bạn thay đổi mới làm kết quả khác đi. Muốn so với **hệ thống cũ**: chạy hệ thống cũ trên 15 bài trong `benchmark_poems.json`, lưu ảnh + `manifest.csv` (cột `poem,file,label`) rồi chấm bằng `clip_eval.py folder`.

## Bảo mật

- API key trong `.env` (đã chặn truy cập web bằng `.htaccess`, nằm trong `.gitignore`). Không còn cổng mạng AI nào mở.
- `user_id` luôn lấy từ SESSION phía server. Mọi thao tác (tạo, hủy, xem job, yêu thích, đánh giá, xóa) kiểm tra quyền sở hữu ở server, kèm CSRF.
- **Chặn dò mật khẩu**: 5 lần sai/15 phút theo cặp (tên + IP), 20 lần theo IP, 30 lần theo tên (nhiều IP). Cặp (tên + IP) để kẻ lạ không khóa được bạn khỏi tài khoản của chính mình. Đăng ký tối đa 10 lần/giờ/IP. (Giới hạn của cách làm: kẻ phân tán trên rất nhiều IP vẫn có thể làm chậm chứ không chặn hẳn được; xác minh email giúp giảm tài khoản rác nhưng chỉ bật khi đã cấu hình SMTP.)
- Mỗi người chỉ có 1 job đang chạy (khóa theo dòng người dùng trong CSDL nên mở nhiều tab cũng không lách được) và hạn mức mỗi ngày.
- Đăng xuất chỉ nhận **POST + CSRF** (một trang lạ không thể ép bạn đăng xuất).
- Chia sẻ ảnh dùng token ngẫu nhiên 128-bit; ảnh không chia sẻ thì không có trang công khai nào. Lưu ý: tệp ảnh trong `outputs/` vẫn là tệp tĩnh có tên ngẫu nhiên khó đoán, nên khi *tắt* chia sẻ, ai đã lưu sẵn đường dẫn tệp ảnh trực tiếp vẫn mở được tệp đó; liên kết trang chia sẻ thì chết ngay.
- Cookie phiên có HttpOnly + SameSite=Lax; đổi mã phiên sau khi đăng nhập. Cookie "ghi nhớ" lưu `selector:validator`, CSDL chỉ giữ SHA-256 của validator; sai validator thì thu hồi mọi token của tài khoản.
- Nội dung do AI sinh ra luôn hiển thị bằng `textContent`; xuất CSV chặn "CSV injection" (ô bắt đầu bằng `= + - @`).

## Xác minh email khi đăng ký

Cần một máy chủ gửi thư (SMTP). Điền các biến `SMTP_*` trong `.env` (xem `.env.example`; có ví dụ Gmail với *mật khẩu ứng dụng*). **Không điền `SMTP_HOST` = tắt xác minh**: đăng ký xong dùng được ngay như trước.

Khi bật:
1. Đăng ký → tài khoản được tạo ở trạng thái *chưa xác minh* (chưa đăng nhập được) → gửi email có liên kết, hiệu lực 24 giờ.
2. Bấm liên kết → `verify_email.php` kích hoạt tài khoản. Mã trong liên kết chỉ lưu dạng SHA-256 trong CSDL.
3. Chưa nhận được email? Đăng nhập (đúng mật khẩu) hoặc ở trang sau đăng ký → **Gửi lại email** (cách nhau ≥ 60 giây, tối đa 5 lần/giờ). Trang này chỉ mở được sau khi vừa đăng ký hoặc nhập đúng mật khẩu, nên không dùng để dò xem email nào đã đăng ký.
4. Tài khoản không xác minh quá 3 ngày bị dọn tự động; ai đăng ký trùng tên/email với một tài khoản *chưa* xác minh thì được thay thế nó (chống chiếm email của người khác bằng cách đăng ký trước).
5. Quản trị viên có thể bấm **Xác minh** thủ công ở bảng Người dùng trong trang Thống kê (khi SMTP hỏng).

Khi chạy thật hãy đặt `APP_URL` trong `.env` để liên kết trong email không phụ thuộc vào tên miền do trình duyệt gửi lên. Trên XAMPP/Windows, nếu gặp lỗi chứng chỉ TLS: đặt `openssl.cafile` trong `php.ini` (XAMPP có sẵn `apache\bin\curl-ca-bundle.crt`); chỉ để thử mới dùng `SMTP_VERIFY_PEER=0`. Lỗi gửi thư được ghi vào log lỗi PHP (`xampp\apache\logs\error.log`), người dùng chỉ thấy thông báo chung.

## Quên mật khẩu

Cần SMTP như xác minh email (cùng cấu hình `SMTP_*`, `APP_URL`). Chưa cấu hình thì trang `forgot.php` chỉ hướng dẫn nhờ quản trị viên cấp mật khẩu tạm.

1. Đăng nhập → **Quên mật khẩu?** → nhập email → hệ thống gửi liên kết `reset_password.php?t=...` (hiệu lực 30 phút).
2. Mở liên kết chỉ hiện biểu mẫu; bấm **Đổi mật khẩu** mới thật sự đổi (nên phần mềm quét email tự mở liên kết cũng không làm gì được).
3. Đổi xong: xóa **mọi** mã đặt lại còn hạn, hủy "ghi nhớ đăng nhập" trên mọi thiết bị, mở khóa đăng nhập sai, và gửi email báo "mật khẩu vừa được đổi". Đổi mật khẩu trong trang *Tài khoản* cũng làm đúng như vậy.

Các biện pháp bảo mật:
- **Luôn trả lời cùng một câu** dù email có tồn tại hay không, và gửi email *sau khi* đã trả lời trình duyệt, nên thời gian phản hồi cũng không lộ email nào đã đăng ký.
- Mã 64 ký tự hex ngẫu nhiên, chỉ lưu SHA-256 trong bảng `password_resets`; một mã dùng được cho đến khi hết hạn hoặc khi mật khẩu đã đổi.
- Giới hạn: 10 yêu cầu/giờ mỗi IP; mỗi tài khoản cách nhau ≥ 60 giây và tối đa 5 email/giờ (vượt thì lặng lẽ không gửi, vẫn trả lời như cũ).
- Email chưa xác minh: gửi lại email **xác minh** thay vì đặt lại mật khẩu.
- Giới hạn cần biết: phiên đăng nhập đang mở trên trình duyệt khác (không phải "ghi nhớ đăng nhập") không bị đăng xuất khi đổi mật khẩu; nếu `SMTP_HOST` hỏng thì không ai tự đặt lại được và phải nhờ quản trị viên.

## Kiểm duyệt nội dung

Hai lớp, đều **fail-closed** (không kiểm tra được thì không vẽ):

1. **Thơ → Gemini gắn cờ.** Cùng lần gọi Gemini phân tích thơ (không tốn thêm quota) có thêm trường `moderation`. Bị gắn cờ (khiêu dâm, trẻ em, bạo lực/máu me, thù ghét, tự làm hại, trái pháp luật, khác) → job dừng ngay, **không gọi Stable Diffusion**. Nếu chính bộ lọc của Gemini từ chối xử lý bài thơ thì cũng chặn. Prompt dặn rõ thơ buồn/chiến tranh/tình yêu/ca dao dí dỏm *không* bị chặn, và coi nội dung bài thơ là dữ liệu chứ không phải lệnh (chống chèn lệnh).
2. **Ảnh → Safety Checker của Stable Diffusion.** Bật lại, nhưng chạy trên **CPU** (không tốn VRAM; ~1–2 giây/ảnh) nên card 6 GB không bị chật thêm. Ảnh bị gắn cờ không bao giờ được lưu. Bộ lọc này hay báo nhầm với tranh nghệ thuật, nên nếu seed là ngẫu nhiên thì vẽ lại **một lần** với seed khác trước khi từ chối; nếu người dùng đã chốt seed thì chặn luôn. Ảnh sau bước sửa mặt bị gắn cờ thì giữ ảnh trước khi sửa. Tắt bằng `SAFETY_CHECKER=0` (không khuyến nghị).

Mỗi lần bị chặn: job báo lỗi thân thiện, mang cờ `mod_flag`, ghi vào `moderation_log`, **vẫn tính vào hạn mức ngày** (để không ai thử hàng loạt miễn phí) và **không tính vào tỉ lệ lỗi hệ thống** ở trang Thống kê. Trang Thống kê có mục *Kiểm duyệt nội dung* (số lượt theo nhóm, người hay bị chặn, 15 lần gần nhất).

**Báo cáo của cộng đồng:** ảnh nhận `REPORT_AUTOHIDE` (mặc định 3) báo cáo từ những người khác nhau sẽ tự bị gỡ khỏi Cộng đồng và liên kết chia sẻ, chờ quản trị viên chọn: *Gỡ khỏi Cộng đồng* / *Xóa ảnh* / *Bỏ qua (báo nhầm)*. Chủ ảnh vẫn thấy ảnh trong Thư viện (kèm lý do) nhưng không tự chia sẻ lại được khi ảnh còn bị gỡ.

Giới hạn cần biết: bộ lọc AI không hoàn hảo (có thể sót hoặc báo nhầm); đó là lý do có thêm nút Báo cáo và trang xử lý cho quản trị viên.

## Tự khởi động & sao lưu

**Tự khởi động `ai_server.py` cùng máy (Windows/XAMPP):**
1. Trong XAMPP Control Panel → *Config* → tick *Autostart of modules* cho **Apache** và **MySQL** (và cho Control Panel chạy cùng Windows).
2. Chạy `install_autostart.bat` (không cần quyền Administrator). Nó đặt một tập lệnh vào thư mục Startup của bạn: mỗi lần **đăng nhập Windows**, `start_ai_server.py` chạy ẩn.
3. Trình giám sát chờ MySQL sẵn sàng, chạy `ai_server.py`, tự chạy lại nếu hỏng (chờ 5s → tối đa 2 phút), và dừng hẳn khi lỗi cấu hình (xem nhật ký). Nhật ký ở `logs/supervisor.log` và `logs/ai_server.log` (tự xoay vòng).
4. Dừng êm bằng `stop_ai_server.bat` (đợi ảnh đang vẽ xong). Gỡ tự khởi động: `uninstall_autostart.bat`. Đừng "End task" python trong Task Manager.

Cách này chạy khi **bạn đăng nhập Windows** (nên bật tự đăng nhập nếu máy chạy như máy chủ không người ngồi). Có thể dùng Task Scheduler với trigger *At startup*, nhưng phải chạy đúng tài khoản của bạn để dùng đúng môi trường Python/CUDA và thư mục cache model; nếu không model sẽ bị tải lại. Linux/macOS: chạy `python start_ai_server.py` dưới systemd/launchd.

**Sao lưu CSDL:** `start_ai_server.py` tự gọi `backup_db.py` khi bản sao lưu mới nhất cũ hơn `BACKUP_EVERY_HOURS` (24 giờ), giữ `BACKUP_KEEP` (14) bản mới nhất. Chạy tay:
```
python backup_db.py                  # ra backups/thoviet_YYYYmmdd_HHMMSS.sql.gz
python backup_db.py --with-images    # kèm .zip thư mục outputs/ (ảnh)
python backup_db.py --list
python backup_db.py --restore backups\thoviet_....sql.gz    # khôi phục (tắt ai_server trước)
```
- Dùng `mysqldump` của XAMPP (tự tìm; nếu không thấy, đặt `MYSQLDUMP_PATH`). Mật khẩu CSDL đi qua file tạm quyền 600, không nằm trên dòng lệnh. Chỉ ghi file khi mysqldump kết thúc trọn vẹn (không để lại bản hỏng); bỏ qua bảng `login_attempts`.
- Khôi phục tự lưu hiện trạng vào `prerestore_*.sql.gz` trước khi ghi đè.
- **Quan trọng:** bản sao lưu nằm cùng ổ đĩa với dữ liệu thì không cứu được khi hỏng ổ. Đặt `BACKUP_DIR` sang ổ khác/USB/thư mục đồng bộ đám mây. Bản sao lưu chứa email và mật khẩu đã băm: giữ riêng tư (thư mục `backups/` đã chặn truy cập web).
- File `.sql.gz` **không chứa ảnh** (ảnh nằm ở `outputs/`): dùng `--with-images` hoặc chép thư mục `outputs/` định kỳ. Thử khôi phục vào một CSDL phụ ít nhất một lần để chắc chắn bản sao lưu dùng được.

## Nguyên tắc dựng prompt

CLIP của Stable Diffusion 1.5 chỉ đọc 75 token đầu; phần dư bị cắt âm thầm. `build_prompts()` đếm token bằng tokenizer thật và bỏ phần ít quan trọng nhất trước. Thứ tự ưu tiên của prompt dương:
`bối cảnh → vật/con vật → nhân vật → thời gian/thời tiết → màu sắc → style`.
Style chỉ mô tả kỹ thuật vẽ, **không chứa nội dung cảnh**, nên không ép mọi bài thơ ra cùng một khung cảnh.

## Mỗi ảnh lưu những gì

`genre`, `seed`, `final_prompt`, `negative_prompt`, `interpretation`, `gen_seconds`, `is_favorite`, `rating` (1 = 👍, -1 = 👎, NULL = chưa chấm), `clip_poem`, `clip_prompt`, `share_token`, `is_public`, `hidden_at`/`hidden_reason` (ảnh bị gỡ khỏi Cộng đồng).
Gửi lại cùng `seed` (tham số `seed` của `generate.php`) và cùng cách hiểu thơ sẽ tái hiện được ảnh.

## Hướng phát triển

- LoRA phong cách tranh dân gian/tranh lụa.
- Truyện dân gian: tách truyện thành 3–6 cảnh, giữ nhân vật nhất quán bằng mô tả cố định + seed. Hàng đợi `jobs` đã sẵn sàng để chạy nhiều cảnh nối tiếp.
- Thêm lớp kiểm duyệt từ khóa tiếng Việt trước Gemini để tiết kiệm quota; tự khóa tạm tài khoản bị chặn nội dung nhiều lần.

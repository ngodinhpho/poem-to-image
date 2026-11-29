<?php
require 'auth.php';
require_once 'icons.php';
require_once 'queue.php';
require_once 'catalog.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Lấy 8 bức ảnh gần nhất của user đang đăng nhập
$recent_images = [];
$reuse_poem = '';
$reuse_seed = '';    // chỉ điền khi mở từ liên kết "dùng lại cả seed và phong cách" (?same=1)
$reuse_style = 'auto';
$active_job = 0;
$quota = ['used' => 0, 'limit' => 0];
if(isset($_SESSION['user_id'])) {
    // CHÚ Ý CHỮ LIMIT 8 Ở CUỐI CÂU LỆNH NÀY
    $stmt = $pdo->prepare("SELECT * FROM images WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 8");
    $stmt->execute([$_SESSION['user_id']]);
    $recent_images = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Từ thư viện bấm "Dùng lại bài thơ này" → điền sẵn thơ vào ô nhập (chỉ lấy thơ của chính user)
    $reuse_id = filter_var($_GET['reuse'] ?? null, FILTER_VALIDATE_INT);
    if ($reuse_id && $reuse_id > 0) {
        $stmt = $pdo->prepare("SELECT prompt, seed, genre FROM images WHERE id = ? AND user_id = ?");
        $stmt->execute([$reuse_id, $_SESSION['user_id']]);
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $reuse_poem = (string)$row['prompt'];
            if (($_GET['same'] ?? '') === '1') {
                $reuse_seed  = ($row['seed'] === null) ? '' : (string)(int)$row['seed'];
                $reuse_style = is_valid_style((string)$row['genre']) ? (string)$row['genre'] : 'auto';
            }
        }
    }

    // Đang có ảnh trong hàng đợi (vừa tải lại trang / mở tab khác)? → trình duyệt tự nối lại để theo dõi.
    try {
        $stmt = $pdo->prepare("SELECT id FROM jobs WHERE user_id = ? AND status IN ('queued','running') ORDER BY id DESC LIMIT 1");
        $stmt->execute([$_SESSION['user_id']]);
        $active_job = (int)$stmt->fetchColumn();
        $quota = ['used' => used_today($pdo, (int)$_SESSION['user_id']), 'limit' => daily_limit()];
    } catch (Throwable $e) {
        error_log('THOVIET index jobs: ' . $e->getMessage());   // chưa chạy schema.sql: trang vẫn mở được
    }
}

// Dữ liệu tối thiểu cho JavaScript (cột mới có thể chưa tồn tại nếu chưa chạy schema.sql → dùng ??)
$recent_js = array_map(function ($r) {
    return [
        'id'     => (int)$r['id'],
        'url'    => image_public_url((string)$r['image_url']),
        'poem'   => (string)$r['prompt'],
        'fav'    => (int)($r['is_favorite'] ?? 0),
        'rating' => (int)($r['rating'] ?? 0),
        'interp' => (string)($r['interpretation'] ?? ''),
        'genre'  => (string)($r['genre'] ?? ''),
        'seed'   => $r['seed'] ?? null,
        'final'  => (string)($r['final_prompt'] ?? ''),
    ];
}, $recent_images);
$json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>THOVIET - Tạo ảnh từ thơ</title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
</head>
<body class="main-layout">

    <?php render_nav('create'); ?>

    <main class="main-content">
        <div class="grid-header">
            <div class="left-header">
                <h1 class="page-title">HỆ THỐNG TẠO ẢNH TỪ THƠ</h1>
            </div>
            <div class="right-header">
                <h3 class="section-title">KẾT QUẢ HIỂN THỊ</h3>
            </div>
        </div>
        
        <div class="content-grid">
            <div class="left-panel">
                <h2>NHẬP CÂU THƠ</h2>
                <div class="sample-row">
                    <span class="sample-label">Thử nhanh:</span>
                    <?php foreach (sample_poems() as $i => [$label, $poem]): ?>
                        <button type="button" class="sample-chip" data-sample="<?= $i ?>" title="<?= htmlspecialchars(str_replace("\n", ' / ', $poem)) ?>"><?= htmlspecialchars($label) ?></button>
                    <?php endforeach; ?>
                </div>
                <textarea id="promptInput" placeholder="Nhập câu thơ hoặc mô tả của bạn vào đây..."><?= htmlspecialchars($reuse_poem) ?></textarea>
                <div class="options-row">
                    <label class="opt opt-style">
                        <span>Phong cách</span>
                        <select id="styleSelect">
                            <option value="auto">Tự động</option>
                            <?php foreach (style_options() as $key => $label): ?>
                                <option value="<?= $key ?>" <?= $reuse_style === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="opt opt-seed" title="Cùng seed + cùng thơ + cùng phong cách cho bố cục gần giống nhau. Để trống để mỗi lần ra một ảnh khác.">
                        <span>Seed</span>
                        <input type="text" id="seedInput" inputmode="numeric" maxlength="10" placeholder="ngẫu nhiên" autocomplete="off" value="<?= htmlspecialchars($reuse_seed) ?>">
                    </label>
                </div>
                <button id="generateBtn" class="btn-bottom-generate">TẠO ẢNH</button>
                <p class="quota-info" id="quotaInfo"></p>
            </div>

            <div class="right-panel">
                <h2 class="section-title mobile-only">KẾT QUẢ HIỂN THỊ</h2>
                <div class="preview-box">
                    <div class="loading-ui" id="loadingUi">
                        <div class="spinner"></div>
                        <p id="loadingText">Đang tạo ảnh AI, vui lòng chờ...</p>
                        <div class="progress-track"><div class="progress-fill" id="progressFill"></div></div>
                        <p class="loading-sub" id="loadingSub"></p>
                        <button type="button" class="link-btn" id="cancelJobBtn" style="display: none;">Hủy yêu cầu</button>
                    </div>

                    <?php if(!empty($recent_images)): ?>
                        <img id="previewImage" class="preview-image" src="<?= htmlspecialchars(image_public_url((string)$recent_images[0]['image_url'])) ?>" alt="Generated Art" style="display: block;">
                    <?php else: ?>
                        <img id="previewImage" class="preview-image" src="" alt="Generated Art">
                    <?php endif; ?>

                    <div class="gen-info-panel" id="genInfo">
                        <p><strong>Bài thơ:</strong> <span id="infoPoem"></span></p>
                        <p><strong>Cách AI hiểu bài thơ:</strong> <span id="infoInterp"></span></p>
                        <p><strong>Prompt gửi cho AI:</strong> <span id="infoPrompt"></span></p>
                        <p><strong>Thể loại:</strong> <span id="infoGenre"></span> · <strong>Seed:</strong> <span id="infoSeed"></span></p>
                        <p><button type="button" class="link-btn" id="btnUseSeed" style="margin-top: 0;">Dùng bài thơ, phong cách và seed này để tạo lại</button></p>
                    </div>

                    <div class="preview-actions" id="previewActions">
                        <button type="button" class="icon-btn fav" id="btnFav" title="Yêu thích"><?= icon('heart') ?></button>
                        <button type="button" class="icon-btn like" id="btnLike" title="Ảnh đẹp, đúng ý thơ"><?= icon('thumb_up') ?></button>
                        <button type="button" class="icon-btn dislike" id="btnDislike" title="Chưa đúng ý thơ"><?= icon('thumb_down') ?></button>
                        <span class="divider"></span>
                        <button type="button" class="icon-btn regen" id="btnRegen" title="Tạo lại từ bài thơ này (ra ảnh khác)"><?= icon('regen') ?></button>
                        <button type="button" class="icon-btn" id="btnInfo" title="Chi tiết lần tạo ảnh"><?= icon('info') ?></button>
                    </div>
                </div>

                <div class="recent-container">
                    <h3 class="section-title" style="margin-bottom: 15px;">Ảnh Gần Đây</h3>
                    
                    <div class="gallery-grid" id="recentGallery">
                        <?php foreach($recent_images as $index => $img): ?>
                            <div class="gallery-item <?= $index == 0 ? 'active' : '' ?>" data-id="<?= (int)$img['id'] ?>" onclick="selectImage(<?= (int)$img['id'] ?>, this)">
                                <img src="<?= htmlspecialchars(image_public_url((string)$img['image_url'])) ?>" alt="Recent Art">
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <script>
        const generateBtn = document.getElementById('generateBtn');
        const promptInput = document.getElementById('promptInput');
        const loadingUi = document.getElementById('loadingUi');
        const loadingText = document.getElementById('loadingText');
        const loadingSub = document.getElementById('loadingSub');
        const progressFill = document.getElementById('progressFill');
        const cancelJobBtn = document.getElementById('cancelJobBtn');
        const quotaInfo = document.getElementById('quotaInfo');
        const styleSelect = document.getElementById('styleSelect');
        const seedInput = document.getElementById('seedInput');
        const btnUseSeed = document.getElementById('btnUseSeed');
        const SAMPLES = <?= json_encode(array_column(sample_poems(), 1), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const previewImage = document.getElementById('previewImage');
        const previewActions = document.getElementById('previewActions');
        const infoPanel = document.getElementById('genInfo');
        const btnFav = document.getElementById('btnFav');
        const btnLike = document.getElementById('btnLike');
        const btnDislike = document.getElementById('btnDislike');
        const btnRegen = document.getElementById('btnRegen');
        const btnInfo = document.getElementById('btnInfo');

        // Chỉ dùng để biết đã đăng nhập chưa; server luôn tự lấy user từ SESSION, không tin giá trị này.
        const currentUserId = <?php echo isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 'null'; ?>;
        const csrfToken = <?= json_encode($_SESSION['csrf_token']) ?>;

        // ---- Dữ liệu các ảnh gần đây (từ CSDL) ----
        const recentData = <?= json_encode($recent_js, $json_flags) ?>;
        const imagesById = {};
        recentData.forEach(it => { imagesById[it.id] = it; });
        let current = recentData.length ? recentData[0] : null;   // ảnh đang hiển thị
        let busy = false;                                          // đang tạo ảnh

        const GENRE_LABELS = {
            ca_dao: 'Ca dao', tinh_yeu: 'Tình yêu', thien_nhien: 'Thiên nhiên',
            yeu_nuoc: 'Yêu nước', co_dien: 'Cổ điển', hien_dai_tru_tinh: 'Hiện đại trữ tình'
        };

        // ---- Thanh nút dưới ảnh + bảng chi tiết ----
        function renderActions() {
            const show = !!current && !busy;
            previewActions.classList.toggle('visible', show);
            if (!show) { infoPanel.classList.remove('open'); return; }

            btnFav.classList.toggle('active', current.fav === 1);
            btnLike.classList.toggle('active', current.rating === 1);
            btnDislike.classList.toggle('active', current.rating === -1);

            // textContent (không phải innerHTML) vì nội dung do AI sinh ra, không được tin cậy.
            document.getElementById('infoPoem').textContent = current.poem || '—';
            document.getElementById('infoInterp').textContent = current.interp || '—';
            document.getElementById('infoPrompt').textContent = current.final || '—';
            document.getElementById('infoGenre').textContent = GENRE_LABELS[current.genre] || current.genre || '—';
            document.getElementById('infoSeed').textContent = (current.seed ?? '') === '' ? '—' : current.seed;
        }

        async function postJson(url, payload) {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...payload, csrf_token: csrfToken })
            });
            let data;
            try { data = await response.json(); }
            catch (e) { throw new Error('Máy chủ trả về dữ liệu không hợp lệ.'); }
            if (data.status !== 'success') throw new Error(data.message || 'Có lỗi xảy ra.');
            return data;
        }
        const postAction = payload => postJson('image_action.php', payload);

        async function runAction(button, payload, apply) {
            const target = current;                      // phòng khi người dùng chọn ảnh khác trong lúc chờ
            if (!target) return;
            button.disabled = true;
            try {
                const data = await postAction({ ...payload, id: target.id });
                apply(target, data);
            } catch (error) {
                alert(error.message);
            } finally {
                button.disabled = false;
                if (current === target) renderActions();
            }
        }

        btnFav.addEventListener('click', () => {
            if (!current) return;
            runAction(btnFav, { action: 'favorite', value: current.fav ? 0 : 1 }, (it, d) => { it.fav = d.is_favorite; });
        });
        btnLike.addEventListener('click', () => {
            if (!current) return;
            runAction(btnLike, { action: 'rate', value: current.rating === 1 ? 0 : 1 }, (it, d) => { it.rating = d.rating; });
        });
        btnDislike.addEventListener('click', () => {
            if (!current) return;
            runAction(btnDislike, { action: 'rate', value: current.rating === -1 ? 0 : -1 }, (it, d) => { it.rating = d.rating; });
        });
        btnInfo.addEventListener('click', () => infoPanel.classList.toggle('open'));
        btnRegen.addEventListener('click', () => {
            if (!current || busy) return;
            promptInput.value = current.poem;            // hiện rõ bài thơ đang được dùng để tạo lại
            startGenerate(current.poem, { seed: '' });   // bỏ seed → server chọn seed mới → ra ảnh khác (phong cách theo ô đang chọn)
        });
        // Đưa thơ + phong cách + seed của ảnh đang xem về ô nhập để người dùng sửa một chi tiết rồi tạo lại
        btnUseSeed.addEventListener('click', () => {
            if (!current || busy) return;
            promptInput.value = current.poem;
            seedInput.value = (current.seed ?? '') === '' ? '' : String(current.seed);
            const hasStyle = [...styleSelect.options].some(o => o.value === current.genre);
            styleSelect.value = hasStyle ? current.genre : 'auto';
            infoPanel.classList.remove('open');
            promptInput.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            promptInput.focus();
        });
        // Thơ mẫu: bấm là điền vào ô nhập
        document.querySelectorAll('.sample-chip').forEach(btn => {
            btn.addEventListener('click', () => {
                if (busy) return;
                promptInput.value = SAMPLES[parseInt(btn.dataset.sample, 10)] || '';
                promptInput.focus();
            });
        });

        // ---- Chọn ảnh trong "Ảnh gần đây" ----
        function selectImage(id, element) {
            const it = imagesById[id];
            if (!it || busy) return;
            document.querySelectorAll('.gallery-item').forEach(el => el.classList.remove('active'));
            element.classList.add('active');
            current = it;
            previewImage.src = it.url;
            previewImage.style.display = 'block';
            infoPanel.classList.remove('open');
            renderActions();
        }

        // ---- Hạn mức tạo ảnh mỗi ngày ----
        const quota = <?= json_encode($quota) ?>;
        function renderQuota() {
            quotaInfo.textContent = quota.limit > 0
                ? 'Hôm nay còn ' + Math.max(0, quota.limit - quota.used) + '/' + quota.limit + ' lượt tạo ảnh'
                : '';
        }

        // ---- Hàng đợi: generate.php xếp hàng → job_status.php hỏi tiến độ mỗi giây ----
        let tickTimer = null, pollTimer = null, startedAt = 0;
        let lastJob = null;            // trạng thái mới nhất của job (từ server)
        let activeJobId = null;
        let userCancelled = false;

        function paintLoading() {
            const j = lastJob;
            let text = 'Đang gửi yêu cầu...', pct = 3, canCancel = false;
            if (j) {
                if (j.state === 'queued') {
                    canCancel = true; pct = 5;
                    if (!j.worker_alive)       text = 'AI server đang tắt — yêu cầu sẽ được xử lý khi bật lại...';
                    else if (j.ahead > 0)      text = 'Đang chờ đến lượt (phía trước còn ' + j.ahead + ' yêu cầu)';
                    else                       text = 'Đang chờ đến lượt vẽ...';
                } else if (j.stage === 'reading')   { text = 'Đang đọc hiểu bài thơ...'; pct = 8; }
                else if (j.stage === 'drawing')     {
                    text = j.total ? 'Đang vẽ ảnh (bước ' + j.step + '/' + j.total + ')' : 'Đang vẽ ảnh...';
                    pct = j.total ? 12 + 78 * j.step / j.total : 12;
                }
                else if (j.stage === 'faces')       { text = 'Đang chỉnh khuôn mặt...'; pct = 92; }
                else if (j.stage === 'finishing')   { text = 'Đang hoàn thiện ảnh...'; pct = 97; }
                else if (j.stage === 'done')        { text = 'Hoàn tất!'; pct = 100; }
            }
            loadingText.textContent = text;
            progressFill.style.width = pct + '%';
            cancelJobBtn.style.display = canCancel ? 'inline-block' : 'none';
            const s = Math.floor((Date.now() - startedAt) / 1000);
            loadingSub.textContent = 'Đã chờ ' + Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
        }

        // Bật/tắt chế độ "đang tạo ảnh" của giao diện
        function setBusy(on) {
            busy = on;
            if (on) {
                lastJob = null; userCancelled = false; startedAt = Date.now();
                generateBtn.disabled = true; styleSelect.disabled = true; seedInput.disabled = true;
                generateBtn.innerText = "ĐANG TẠO...";
                generateBtn.style.backgroundColor = "var(--text-muted)";
                previewImage.style.display = 'none';
                loadingUi.classList.add('active');
                renderActions();                          // ẩn thanh nút trong lúc chờ
                paintLoading();
                tickTimer = setInterval(paintLoading, 500);
            } else {
                clearInterval(tickTimer); clearTimeout(pollTimer);
                tickTimer = pollTimer = null; activeJobId = null;
                progressFill.style.width = '0';
                loadingUi.classList.remove('active');
                cancelJobBtn.style.display = 'none';
                // Nếu tạo ảnh lỗi/hủy thì hiện lại ảnh đang xem.
                if (previewImage.getAttribute('src')) previewImage.style.display = 'block';
                renderActions();
                generateBtn.disabled = false; styleSelect.disabled = false; seedInput.disabled = false;
                generateBtn.innerText = "TẠO ẢNH";
                generateBtn.style.backgroundColor = "";
            }
        }

        function onJobDone(img) {
            const it = { id: img.id, url: img.url, poem: img.poem, fav: img.fav, rating: img.rating,
                         interp: img.interp, genre: img.genre, seed: img.seed, final: img.final };
            imagesById[it.id] = it;
            addRecentImageToUI(it);
            current = it;
            previewImage.src = it.url;
        }

        // Theo dõi một job tới khi xong/lỗi. Hỏi nối tiếp (không chồng yêu cầu); mất mạng tạm thời thì thử lại.
        function followJob(jobId) {
            activeJobId = jobId;
            return new Promise(resolve => {
                let failures = 0;
                const finish = () => { clearTimeout(pollTimer); resolve(); };
                const tick = async () => {
                    try {
                        const r = await fetch('job_status.php?id=' + jobId, { cache: 'no-store' });
                        if (r.status === 401) { window.location.href = 'login.php'; return finish(); }
                        const d = await r.json();
                        if (d.status !== 'ok') throw new Error(d.message || 'Không đọc được trạng thái');
                        failures = 0;
                        lastJob = d.job;
                        paintLoading();
                        if (lastJob.state === 'done') {
                            if (lastJob.image) onJobDone(lastJob.image);
                            return finish();
                        }
                        if (lastJob.state === 'error') {
                            if (!lastJob.flagged) { quota.used = Math.max(0, quota.used - 1); renderQuota(); }   // job lỗi/hủy không tính vào hạn mức (trừ khi bị chặn vì nội dung)
                            if (!userCancelled) alert("Lỗi: " + (lastJob.message || "Không xác định"));
                            return finish();
                        }
                    } catch (e) {
                        if (++failures >= 30) {      // ~30 giây liên tục không liên lạc được máy chủ
                            alert("Mất kết nối tới máy chủ. Ảnh của bạn (nếu đã xếp hàng) vẫn sẽ được tạo — tải lại trang để xem.");
                            return finish();
                        }
                    }
                    pollTimer = setTimeout(tick, 1000);
                };
                tick();
            });
        }

        cancelJobBtn.addEventListener('click', async () => {
            if (!activeJobId) return;
            userCancelled = true;
            cancelJobBtn.disabled = true;
            try { await postJson('job_cancel.php', { job_id: activeJobId }); }
            catch (error) { userCancelled = false; alert(error.message); }
            finally { cancelJobBtn.disabled = false; }
        });

        // ---- Tạo ảnh ----
        // opts.seed: ghi đè ô seed (chuỗi rỗng = bỏ seed). Mặc định lấy từ ô Seed và ô Phong cách trên màn hình.
        async function startGenerate(promptText, opts = {}) {
            if (busy) return;
            if (!promptText) {
                alert("Vui lòng nhập câu thơ hoặc mô tả trước khi tạo ảnh!");
                return;
            }
            const seed = ('seed' in opts ? opts.seed : seedInput.value).trim();
            if (seed !== '' && !/^\d{1,10}$/.test(seed)) {
                alert("Seed phải là số nguyên không âm (tối đa 10 chữ số), hoặc để trống để ngẫu nhiên.");
                seedInput.focus();
                return;
            }
            if (!currentUserId) {
                alert("Bạn phải đăng nhập mới có thể tạo ảnh!");
                window.location.href = "login.php";
                return;
            }

            setBusy(true);
            try {
                // generate.php chỉ xếp hàng rồi trả lời ngay; việc vẽ ảnh do worker Python làm.
                const response = await fetch('generate.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        poem: promptText, csrf_token: csrfToken,
                        ...(styleSelect.value !== 'auto' ? { style: styleSelect.value } : {}),
                        ...(seed !== '' ? { seed } : {})
                    })
                });

                let data;
                try { data = await response.json(); }
                catch (e) { throw new Error('Máy chủ trả về dữ liệu không hợp lệ (kiểm tra log PHP/Apache).'); }

                if (data.quota) { quota.used = data.quota.used; quota.limit = data.quota.limit; renderQuota(); }

                if (data.status === 'queued' || (response.status === 429 && data.job_id)) {
                    // 429 kèm job_id = bạn đã có ảnh đang chạy (ví dụ từ tab khác) → theo dõi luôn ảnh đó
                    await followJob(data.job_id);
                } else {
                    alert("Lỗi: " + (data.message || "Không xác định"));
                }
            } catch (error) {
                console.error("Lỗi:", error);
                alert("Không thể tạo ảnh: " + error.message);
            } finally {
                setBusy(false);
            }
        }

        generateBtn.addEventListener('click', () => startGenerate(promptInput.value.trim()));

        function addRecentImageToUI(it) {
            // 1. Tạo ô chứa ảnh mới (dựng bằng DOM, không ghép chuỗi HTML)
            const item = document.createElement('div');
            item.className = 'gallery-item active';
            item.dataset.id = it.id;
            const img = document.createElement('img');
            img.src = it.url;
            img.alt = 'Recent Art';
            item.appendChild(img);
            item.onclick = function() { selectImage(it.id, this); };

            // 2. Xóa viền sáng (active) của các ảnh cũ
            document.querySelectorAll('.gallery-item').forEach(el => el.classList.remove('active'));

            // 3. Đẩy ảnh mới lên vị trí đầu tiên
            const recentGallery = document.getElementById('recentGallery');
            recentGallery.prepend(item);

            // 4. Giữ tối đa 8 ảnh gần đây
            while (recentGallery.children.length > 8) {
                recentGallery.removeChild(recentGallery.lastChild);
            }
        }

        renderActions();
        renderQuota();

        // Trang vừa tải lại mà đang có ảnh trong hàng đợi → nối lại theo dõi
        const resumeJobId = <?= (int)$active_job ?>;
        if (resumeJobId > 0 && currentUserId) {
            setBusy(true);
            followJob(resumeJobId).finally(() => setBusy(false));
        }
    </script>
</body>
</html>
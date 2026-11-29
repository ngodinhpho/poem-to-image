<?php
// Giao diện thích / không thích / báo cáo dùng chung cho community.php và share.php.
// Dùng: render_social_bar($row) cho mỗi ảnh; render_report_modal() + social_script() một lần ở cuối trang.
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/social.php';

// $r cần: id, likes, dislikes, my_vote (-1|0|1), my_report (0|1), is_own (bool), is_public (bool)
function render_social_bar(array $r): string {
    $id = (int)$r['id'];
    $own = !empty($r['is_own']);
    $my = (int)($r['my_vote'] ?? 0);
    $h = '<div class="social-bar" data-id="' . $id . '">';
    if (!empty($r['is_public'])) {
        $dis = $own ? ' disabled title="Bạn không thể bình chọn ảnh của mình"' : '';
        $h .= '<button type="button" class="vote-btn up' . ($my === 1 ? ' active' : '') . '" data-vote="1" aria-label="Thích"' . ($own ? $dis : ' title="Thích"') . '>'
            . icon('thumb_up') . '<span class="n" data-count="likes">' . (int)$r['likes'] . '</span></button>';
        $h .= '<button type="button" class="vote-btn down' . ($my === -1 ? ' active' : '') . '" data-vote="-1" aria-label="Không thích"' . ($own ? $dis : ' title="Không thích"') . '>'
            . icon('thumb_down') . '<span class="n" data-count="dislikes">' . (int)$r['dislikes'] . '</span></button>';
    }
    if (!$own) {
        $done = !empty($r['my_report']);
        $h .= '<button type="button" class="report-btn' . ($done ? ' done' : '') . '" data-report="1"' . ($done ? ' disabled' : '')
            . ' title="Báo cáo ảnh vi phạm chính sách của hệ thống">' . ($done ? 'Đã báo cáo' : 'Báo cáo') . '</button>';
    }
    return $h . '</div>';
}

function render_report_modal(): void { ?>
    <div class="modal-overlay" id="reportModal" role="dialog" aria-modal="true" aria-labelledby="reportTitle">
        <div class="modal-box report-box">
            <button type="button" class="modal-close" id="reportClose" aria-label="Đóng">&times;</button>
            <div class="modal-body">
                <h3 id="reportTitle">Báo cáo ảnh vi phạm</h3>
                <p class="muted">Ảnh vi phạm chính sách của hệ thống (xem <a href="terms.php" target="_blank" class="auth-link">Điều khoản dịch vụ</a>) sẽ được quản trị viên xem xét. Báo cáo sai sự thật có thể bị hạn chế tài khoản.</p>
                <label class="report-field"><span>Lý do</span>
                    <select id="reportReason">
                        <option value="">— Chọn lý do —</option>
                        <?php foreach (REPORT_REASONS as $k => $label): ?>
                            <option value="<?= $k ?>"><?= htmlspecialchars($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="report-field"><span>Ghi chú (không bắt buộc)</span>
                    <textarea id="reportNote" maxlength="300" rows="3" placeholder="Mô tả ngắn gọn vấn đề..."></textarea>
                </label>
                <p class="report-msg" id="reportMsg" role="status"></p>
                <div class="report-actions">
                    <button type="button" class="search-btn" id="reportSend">Gửi báo cáo</button>
                    <button type="button" class="link-btn" id="reportCancel">Hủy</button>
                </div>
            </div>
        </div>
    </div>
<?php }

function social_script(bool $logged): void {
    $csrf = $_SESSION['csrf_token'] ?? '';
    ?>
    <script>
    (function () {
        const csrf = <?= json_encode($csrf) ?>;
        const logged = <?= $logged ? 'true' : 'false' ?>;

        async function post(payload) {
            const r = await fetch('community_action.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...payload, csrf_token: csrf })
            });
            let d; try { d = await r.json(); } catch (e) { throw new Error('Máy chủ trả về dữ liệu không hợp lệ.'); }
            if (d.status !== 'success') { const err = new Error(d.message || 'Có lỗi xảy ra.'); err.login = !!d.login; throw err; }
            return d;
        }
        function needLogin() {
            if (confirm('Bạn cần đăng nhập để thực hiện thao tác này. Đến trang đăng nhập?')) location.href = 'login.php';
        }

        // ---- Thích / không thích ----
        document.addEventListener('click', async (e) => {
            const btn = e.target.closest('.vote-btn');
            if (!btn || btn.disabled) return;
            if (!logged) return needLogin();
            const bar = btn.closest('.social-bar');
            const want = parseInt(btn.dataset.vote, 10);
            const was = bar.querySelector('.vote-btn.active');
            const cur = was ? parseInt(was.dataset.vote, 10) : 0;
            bar.querySelectorAll('.vote-btn').forEach(b => b.disabled = true);
            try {
                const d = await post({ action: 'vote', id: parseInt(bar.dataset.id, 10), value: cur === want ? 0 : want });
                bar.querySelector('[data-count="likes"]').textContent = d.likes;
                bar.querySelector('[data-count="dislikes"]').textContent = d.dislikes;
                bar.querySelectorAll('.vote-btn').forEach(b => b.classList.toggle('active', parseInt(b.dataset.vote, 10) === d.my_vote));
            } catch (err) { if (err.login) needLogin(); else alert(err.message); }
            finally { bar.querySelectorAll('.vote-btn').forEach(b => b.disabled = false); }
        });

        // ---- Báo cáo ----
        const modal = document.getElementById('reportModal');
        if (!modal) return;
        const reason = document.getElementById('reportReason');
        const note = document.getElementById('reportNote');
        const msg = document.getElementById('reportMsg');
        const send = document.getElementById('reportSend');
        let target = null, lastFocus = null;

        function openReport(bar) {
            target = bar; reason.value = ''; note.value = ''; msg.textContent = ''; msg.className = 'report-msg';
            send.disabled = false; lastFocus = document.activeElement;
            modal.classList.add('open'); document.documentElement.classList.add('modal-open'); reason.focus();
        }
        function closeReport() {
            modal.classList.remove('open'); document.documentElement.classList.remove('modal-open');
            if (lastFocus) lastFocus.focus();
        }
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('.report-btn');
            if (!btn || btn.disabled) return;
            if (!logged) return needLogin();
            openReport(btn.closest('.social-bar'));
        });
        document.getElementById('reportClose').addEventListener('click', closeReport);
        document.getElementById('reportCancel').addEventListener('click', closeReport);
        modal.addEventListener('click', (e) => { if (e.target === modal) closeReport(); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal.classList.contains('open')) closeReport(); });

        send.addEventListener('click', async () => {
            if (!target) return;
            if (!reason.value) { msg.textContent = 'Vui lòng chọn lý do.'; msg.className = 'report-msg err'; return; }
            send.disabled = true;
            try {
                const d = await post({ action: 'report', id: parseInt(target.dataset.id, 10), reason: reason.value, note: note.value });
                const b = target.querySelector('.report-btn');
                if (b) { b.textContent = 'Đã báo cáo'; b.classList.add('done'); b.disabled = true; }
                msg.textContent = d.message; msg.className = 'report-msg ok';
                setTimeout(closeReport, 1400);
            } catch (err) {
                if (err.login) { closeReport(); needLogin(); return; }
                msg.textContent = err.message; msg.className = 'report-msg err'; send.disabled = false;
            }
        });
    })();
    </script>
<?php }

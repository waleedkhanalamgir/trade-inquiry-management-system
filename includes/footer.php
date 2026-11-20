</main>
<footer class="footer">
    <p>Inquiry Management System &copy; <?= date('Y') ?></p>
</footer>

<!-- Attachment preview: every download.php link opens here first, with Download / Cancel. -->
<div class="fp-modal" id="filePreviewModal" hidden role="dialog" aria-modal="true" aria-labelledby="filePreviewTitle">
    <div class="fp-backdrop" data-fp-close></div>
    <div class="fp-dialog">
        <div class="fp-head">
            <div style="min-width:0;">
                <h3 id="filePreviewTitle">Attachment</h3>
                <p id="filePreviewName"></p>
            </div>
            <button type="button" class="fp-x" data-fp-close aria-label="Close">&times;</button>
        </div>
        <div class="fp-view" id="filePreviewView"></div>
        <div class="fp-foot">
            <button type="button" class="btn btn-outline" data-fp-close>Cancel</button>
            <a class="btn btn-primary" id="filePreviewDownload" href="#" data-no-preview>&#11015; Download</a>
        </div>
    </div>
</div>
<style>
    .fp-modal { position:fixed; inset:0; z-index:3000; display:flex; align-items:center; justify-content:center; padding:16px; }
    .fp-modal[hidden] { display:none; }
    .fp-backdrop { position:absolute; inset:0; background:rgba(15,23,42,0.55); backdrop-filter:blur(2px); animation:fpFade .15s ease-out; }
    .fp-dialog { position:relative; width:100%; max-width:960px; height:calc(100vh - 32px); display:flex; flex-direction:column;
        background:var(--surface-card, #fff); border:1px solid var(--border, rgba(0,0,0,0.1)); border-radius:14px;
        box-shadow:0 24px 60px rgba(0,0,0,0.3); animation:fpPop .18s ease-out; overflow:hidden; }
    .fp-head { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:16px 22px 12px; border-bottom:1px solid var(--border, rgba(0,0,0,0.1)); }
    .fp-head h3 { margin:0; font-size:1.1rem; }
    .fp-head p { margin:4px 0 0; font-size:0.85rem; opacity:.65; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .fp-x { background:none; border:0; font-size:1.6rem; line-height:1; cursor:pointer; color:inherit; opacity:.6; padding:0 4px; }
    .fp-x:hover { opacity:1; }
    .fp-view { flex:1; min-height:0; background:var(--bg-body, #f1f5f9); display:flex; align-items:center; justify-content:center; overflow:auto; }
    .fp-view iframe { width:100%; height:100%; border:0; background:#fff; }
    .fp-view img { max-width:100%; max-height:100%; object-fit:contain; }
    .fp-docx { align-self:flex-start; width:100%; min-width:0; }
    .fp-docx .docx-wrapper { background:transparent; padding:16px; }
    .fp-none { text-align:center; padding:40px 20px; }
    .fp-none .fp-big { font-size:3rem; line-height:1; margin-bottom:10px; }
    .fp-foot { display:flex; justify-content:flex-end; gap:10px; padding:12px 22px; border-top:1px solid var(--border, rgba(0,0,0,0.1)); }
    body.fp-open { overflow:hidden; }
    @keyframes fpFade { from { opacity:0; } }
    @keyframes fpPop { from { opacity:0; transform:translateY(12px) scale(.98); } }
    @media (max-width: 600px) {
        .fp-modal { padding:0; align-items:flex-end; }
        .fp-dialog { height:92vh; border-radius:14px 14px 0 0; }
    }
</style>
<script>
(function () {
    var modal = document.getElementById('filePreviewModal');
    var view = document.getElementById('filePreviewView');
    var dl = document.getElementById('filePreviewDownload');
    if (!modal) return;
    var title = document.getElementById('filePreviewName');
    var objectUrl = null;
    var openId = 0;
    var docxLibs = null;
    function close() {
        openId++;
        modal.hidden = true;
        view.innerHTML = '';
        document.body.classList.remove('fp-open');
        if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
    }
    function message(name, text) {
        view.innerHTML = '<div class="fp-none"><div class="fp-big">&#128196;</div><strong></strong><p class="text-muted"></p></div>';
        view.querySelector('strong').textContent = name;
        view.querySelector('p').textContent = text;
    }
    function loadScript(src) {
        return new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = src; s.onload = resolve; s.onerror = reject;
            document.head.appendChild(s);
        });
    }
    // The Word viewer is only fetched the first time a .docx is opened.
    function loadDocxLibs() {
        if (!docxLibs) {
            var base = <?= json_encode(APP_URL . '/assets/vendor/') ?>;
            docxLibs = loadScript(base + 'jszip.min.js').then(function () { return loadScript(base + 'docx-preview.min.js'); });
            docxLibs.catch(function () { docxLibs = null; });
        }
        return docxLibs;
    }
    function showDocx(name, getData, id) {
        message(name, 'Loading preview...');
        Promise.all([getData(), loadDocxLibs()]).then(function (r) {
            if (id !== openId) return;
            var page = document.createElement('div');
            page.className = 'fp-docx';
            return window.docx.renderAsync(r[0], page, page, { inWrapper: true, breakPages: true }).then(function () {
                if (id !== openId) return;
                view.innerHTML = '';
                view.appendChild(page);
            });
        }).catch(function () {
            if (id === openId) message(name, 'This document could not be previewed. Please download it to open it.');
        });
    }
    // src is a download.php URL, or a File the user picked but has not saved yet.
    function open(name, src) {
        var id = ++openId;
        var isFile = typeof src !== 'string';
        var ext = (name.split('.').pop() || '').toLowerCase();
        var inline = isFile ? null : src + (src.indexOf('?') >= 0 ? '&' : '?') + 'inline=1';
        if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
        if (isFile && ext !== 'docx') { objectUrl = URL.createObjectURL(src); inline = objectUrl; }
        title.textContent = name;
        dl.style.display = isFile ? 'none' : '';
        if (!isFile) { dl.href = src; dl.setAttribute('download', name); }
        view.innerHTML = '';
        if (['jpg', 'jpeg', 'png', 'gif'].indexOf(ext) >= 0) {
            var img = document.createElement('img');
            img.onerror = function () {
                if (id === openId) message(name, isFile
                    ? 'This image could not be shown.'
                    : 'This image could not be loaded. The file may be missing from the server.');
            };
            img.src = inline; img.alt = name;
            view.appendChild(img);
        } else if (ext === 'pdf') {
            var fr = document.createElement('iframe');
            fr.src = inline; fr.title = name;
            view.appendChild(fr);
        } else if (ext === 'docx') {
            showDocx(name, function () {
                if (isFile) return src.arrayBuffer();
                return fetch(inline, { credentials: 'same-origin' }).then(function (res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.arrayBuffer();
                });
            }, id);
        } else {
            message(name, isFile
                ? 'Preview is not available for this file type.'
                : 'Preview is not available for this file type. Click Download to open it.');
        }
        modal.hidden = false;
        document.body.classList.add('fp-open');
    }
    window.fpPreview = open;
    document.addEventListener('click', function (e) {
        if (!modal.hidden && e.target.closest('[data-fp-close]')) { close(); return; }
        var link = e.target.closest('a[href*="download.php?"]');
        if (!link || link.hasAttribute('data-no-preview') || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        e.stopPropagation();
        var url = link.href.replace(/([?&])inline=1(&|$)/, '$1').replace(/[?&]$/, '');
        var name = decodeURIComponent(((url.match(/[?&]file=([^&]*)/) || [])[1] || 'file').replace(/\+/g, ' '));
        open(name, url);
    }, true);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.hidden) { e.stopImmediatePropagation(); close(); }
    }, true);
})();
</script>
<script src="<?= APP_URL ?>/assets/multi-file.js"></script>
<?php require_once __DIR__ . '/ai.php'; if (is_logged_in() && ai_enabled() && !is_embed()): ?>
<!-- AI assistant: chat button on every page (see chat/api.php). -->
<link rel="stylesheet" href="<?= APP_URL ?>/assets/chat.css">
<div class="ai-chat" id="aiChat" data-api="<?= APP_URL ?>/chat/api.php" data-confirm="<?= APP_URL ?>/chat/confirm.php" data-csrf="<?= h(csrf_token()) ?>">
    <div class="ai-panel" hidden>
        <div class="ai-head">
            <strong>Assistant</strong>
            <button type="button" class="ai-new">New chat</button>
            <button type="button" class="ai-close" aria-label="Close">&times;</button>
        </div>
        <div class="ai-log"><div class="ai-msg ai-bot">Hello <?= h(current_user()['name'] ?? '') ?>! How can I help?</div></div>
        <form class="ai-form">
            <textarea placeholder="Type a message…" maxlength="2000"></textarea>
            <button class="btn btn-primary btn-sm" type="submit">Send</button>
        </form>
    </div>
    <button type="button" class="ai-toggle" aria-label="Open assistant">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
    </button>
</div>
<script src="<?= APP_URL ?>/assets/chat.js"></script>
<?php endif; ?>
</body>
</html>

// AI assistant chat window. Sends each message to chat/api.php and shows the
// answer. Text is always inserted with textContent, never as HTML.
(function () {
    var root = document.getElementById('aiChat');
    if (!root) return;
    var panel = root.querySelector('.ai-panel');
    var log = root.querySelector('.ai-log');
    var form = root.querySelector('.ai-form');
    var input = form.querySelector('textarea');
    var sendBtn = form.querySelector('button[type=submit]');
    var apiUrl = root.getAttribute('data-api');
    var confirmUrl = root.getAttribute('data-confirm');
    var csrf = root.getAttribute('data-csrf');

    function bubble(who, text) {
        var el = document.createElement('div');
        el.className = 'ai-msg ai-' + who;
        el.textContent = text;
        log.appendChild(el);
        log.scrollTop = log.scrollHeight;
        return el;
    }
    function post(fields, url) {
        var body = new FormData();
        body.append('csrf_token', csrf);
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        return fetch(url || apiUrl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (res) { return res.json(); });
    }

    // A change the assistant prepared: nothing is saved until Confirm.
    function actionCard(action) {
        var card = document.createElement('div');
        card.className = 'ai-action';
        var text = document.createElement('div');
        text.textContent = action.summary;
        card.appendChild(text);
        var row = document.createElement('div');
        row.className = 'ai-action-buttons';
        if (action.danger) card.classList.add('ai-action-danger');
        var confirmLabel = action.danger ? 'Delete permanently' : 'Confirm';
        var confirmClass = action.danger ? 'btn btn-danger btn-sm' : 'btn btn-primary btn-sm';
        [['confirm', confirmLabel, confirmClass], ['cancel', 'Cancel', 'btn btn-outline btn-sm']].forEach(function (b) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = b[2];
            btn.textContent = b[1];
            btn.addEventListener('click', function () {
                // A permanent change gets a second, browser-level check.
                if (b[0] === 'confirm' && action.danger && !window.confirm(action.summary + '\n\nAre you sure?')) return;
                row.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
                post({ token: action.token, decision: b[0] }, confirmUrl)
                    .then(function (data) {
                        row.remove();
                        bubble(data.error ? 'error' : 'bot', data.error || data.message);
                        if (b[0] === 'confirm' && !data.error) card.classList.add('ai-action-done');
                    })
                    .catch(function () {
                        row.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
                        bubble('error', 'Could not reach the server. Try again.');
                    });
            });
            row.appendChild(btn);
        });
        card.appendChild(row);
        log.appendChild(card);
        log.scrollTop = log.scrollHeight;
    }

    root.querySelector('.ai-toggle').addEventListener('click', function () {
        panel.hidden = !panel.hidden;
        if (!panel.hidden) input.focus();
    });
    root.querySelector('.ai-close').addEventListener('click', function () { panel.hidden = true; });
    root.querySelector('.ai-new').addEventListener('click', function () {
        post({ reset: '1' }).catch(function () {});
        log.innerHTML = '';
        bubble('bot', 'New chat started. How can I help?');
    });

    // Enter sends, Shift+Enter makes a new line.
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = input.value.trim();
        if (!text || sendBtn.disabled) return;
        bubble('user', text);
        input.value = '';
        sendBtn.disabled = true;
        var wait = bubble('bot ai-wait', 'Thinking…');
        post({ message: text })
            .then(function (data) {
                wait.remove();
                if (data.answer !== undefined) {
                    if (data.answer) bubble('bot', data.answer);
                    (data.actions || []).forEach(actionCard);
                } else {
                    bubble('error', data.error || 'Something went wrong.');
                }
            })
            .catch(function () {
                wait.remove();
                bubble('error', 'Could not reach the server. Check your connection and try again.');
            })
            .finally(function () { sendBtn.disabled = false; input.focus(); });
    });
})();

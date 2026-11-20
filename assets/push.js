/*
 * Desktop notifications: registers the service worker and subscribes this
 * browser once the user clicks "Enable desktop alerts".
 * Settings come from data-* attributes on #pushToggle (set in header.php).
 */
(function () {
    var btn = document.getElementById('pushToggle');
    if (!btn) return;
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !window.isSecureContext) {
        btn.style.display = 'none';   // e.g. plain http:// or an old browser
        return;
    }
    var swUrl = btn.getAttribute('data-sw');
    var saveUrl = btn.getAttribute('data-save');
    var key = btn.getAttribute('data-key');
    var csrf = btn.getAttribute('data-csrf');

    function keyBytes(b64) {
        var pad = '='.repeat((4 - b64.length % 4) % 4);
        var raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
        return out;
    }

    function send(sub, action) {
        var fd = new FormData();
        fd.append('csrf_token', csrf);
        fd.append('action', action || 'save');
        fd.append('subscription', JSON.stringify(sub));
        return fetch(saveUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
    }

    function show(on) {
        btn.style.display = '';
        btn.classList.toggle('push-on', on);
        btn.title = on ? 'Desktop alerts are on (click to turn off)' : 'Turn on desktop alerts';
        btn.setAttribute('aria-label', btn.title);
    }

    navigator.serviceWorker.register(swUrl).then(function (reg) {
        return reg.pushManager.getSubscription().then(function (sub) {
            if (sub && Notification.permission === 'granted') {
                send(sub);            // keep the server copy linked to whoever is logged in
                show(true);
            } else {
                show(false);
            }

            btn.addEventListener('click', function () {
                reg.pushManager.getSubscription().then(function (cur) {
                    if (cur) {
                        // Turn off on this PC.
                        send(cur, 'remove');
                        return cur.unsubscribe().then(function () { show(false); });
                    }
                    return Notification.requestPermission().then(function (perm) {
                        if (perm !== 'granted') {
                            alert('Notifications are blocked. Click the lock icon next to the address bar, allow Notifications, then try again.');
                            return;
                        }
                        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) })
                            .then(function (s) { return send(s).then(function () { show(true); }); });
                    });
                }).catch(function (e) { alert('Could not turn on desktop alerts: ' + e.message); });
            });
        });
    }).catch(function () { btn.style.display = 'none'; });
})();

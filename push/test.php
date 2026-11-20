<?php
/**
 * Desktop alerts check: sends a test pop-up to YOU and shows what happened.
 * Open: https://cat.com.pk/ims/push/test.php
 */
$pageTitle = 'Desktop Alerts Test';
require_once __DIR__ . '/../includes/header.php';

$checks = [
    'HTTPS'                 => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
    'PHP version >= 7.3'    => version_compare(PHP_VERSION, '7.3', '>='),
    'OpenSSL ECDH'          => function_exists('openssl_pkey_derive'),
    'cURL'                  => function_exists('curl_init'),
    'Server key'            => (bool)push_vapid($mysqli),
    'sw.js in IMS folder'   => is_file(__DIR__ . '/../sw.js'),
];
$st = $mysqli->prepare("SELECT COUNT(*) c FROM push_subscriptions WHERE user_id = ?");
$st->bind_param('i', $me['id']);
$st->execute();
$myPcs = (int)$st->get_result()->fetch_assoc()['c'];

$report = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $report = push_to_user($mysqli, (int)$me['id'], 'IMS - Test', 'Desktop alerts are working on this PC.', APP_URL . '/dashboard.php');
}
?>
<div class="page-header"><h1 class="page-title">Desktop Alerts Test</h1></div>
<div class="card">
    <h3>1. Server checks</h3>
    <table>
        <?php foreach ($checks as $label => $ok): ?>
            <tr><td><?= h($label) ?></td><td><?= $ok ? '<span style="color:green;">OK</span>' : '<strong style="color:#c00;">PROBLEM</strong>' ?></td></tr>
        <?php endforeach; ?>
        <tr><td>PCs with alerts on for <?= h($me['name']) ?></td><td><?= $myPcs ? $myPcs : '<strong style="color:#c00;">0 - click the monitor icon in the top bar first</strong>' ?></td></tr>
    </table>

    <h3 style="margin-top:16px;">2. This browser</h3>
    <p id="pushBrowser">Checking...</p>

    <h3 style="margin-top:16px;">2b. Pop-up straight from this browser (no server)</h3>
    <button class="btn btn-outline" type="button" id="localPopup">Show local pop-up</button>
    <span id="localResult" class="text-muted" style="margin-left:8px;"></span>
    <p class="text-muted" style="margin-top:6px;">If even this does not appear, Windows or Chrome is hiding pop-ups on this PC - it is not the IMS.</p>

    <h3 style="margin-top:16px;">3. Send a test pop-up to yourself</h3>
    <form method="post">
        <?= csrf_field() ?>
        <button class="btn" type="submit">Send test pop-up</button>
    </form>
    <?php if ($report !== null): ?>
        <pre style="margin-top:10px; white-space:pre-wrap;"><?= h(implode("\n", $report ?: ['Nothing was sent.'])) ?></pre>
        <p class="text-muted">HTTP 201 = delivered to Google/Microsoft. If it says sent OK but no pop-up shows, the block is on the PC (see notes below).</p>
    <?php endif; ?>

    <h3 style="margin-top:16px;">Notes</h3>
    <ul>
        <li>You never get a pop-up for your <strong>own</strong> action. To test real alerts, use two users: one does the action, the other receives.</li>
        <li>Windows: Settings → System → Notifications → turn on for Chrome/Edge, and turn off Focus assist / Do not disturb.</li>
        <li>Chrome: lock icon next to the address → Notifications → Allow.</li>
    </ul>
</div>
<script>
(function () {
    var el = document.getElementById('pushBrowser');
    var out = [];
    out.push('Secure (https): ' + (window.isSecureContext ? 'OK' : 'NO'));
    out.push('Push supported: ' + (('serviceWorker' in navigator && 'PushManager' in window) ? 'OK' : 'NO'));
    out.push('Permission: ' + (window.Notification ? Notification.permission : 'not supported'));
    if (!('serviceWorker' in navigator)) { el.textContent = out.join(' | '); return; }
    document.getElementById('localPopup').addEventListener('click', function () {
        var r = document.getElementById('localResult');
        Notification.requestPermission().then(function (perm) {
            if (perm !== 'granted') { r.textContent = 'Permission: ' + perm + ' - allow notifications for this site.'; return; }
            return navigator.serviceWorker.getRegistration('<?= APP_URL ?>/').then(function (reg) {
                if (!reg) { r.textContent = 'Service worker not registered - reload with Ctrl+F5.'; return; }
                return reg.showNotification('IMS - Local test', { body: 'If you see this, Windows and Chrome allow pop-ups.' })
                    .then(function () { r.textContent = 'Shown by the browser. Did it appear?'; });
            });
        }).catch(function (e) { r.textContent = 'Error: ' + e.message; });
    });
    navigator.serviceWorker.getRegistration('<?= APP_URL ?>/').then(function (reg) {
        out.push('Service worker: ' + (reg ? 'registered' : 'NOT registered'));
        if (!reg) { el.textContent = out.join(' | '); return; }
        return reg.pushManager.getSubscription().then(function (s) {
            out.push('This PC subscribed: ' + (s ? 'YES' : 'NO (click the monitor icon)'));
            el.textContent = out.join(' | ');
        });
    });
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>

<?php
/**
 * Saves (or removes) this browser's push subscription for the logged-in user.
 * Called by assets/push.js. Returns JSON.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/webpush.php';

header('Content-Type: application/json');

if (!is_logged_in()) { echo json_encode(['ok' => false, 'error' => 'login']); exit; }
if (!hash_equals($_SESSION['csrf_token'] ?? '', (string)($_POST['csrf_token'] ?? ''))) {
    echo json_encode(['ok' => false, 'error' => 'csrf']);
    exit;
}

push_tables($mysqli);
$sub = json_decode((string)($_POST['subscription'] ?? ''), true);
$endpoint = (string)($sub['endpoint'] ?? '');
if (!preg_match('#^https://#', $endpoint) || strlen($endpoint) > 1000) {
    echo json_encode(['ok' => false, 'error' => 'bad subscription']);
    exit;
}
$hash = hash('sha256', $endpoint);

if (($_POST['action'] ?? 'save') === 'remove') {
    $st = $mysqli->prepare("DELETE FROM push_subscriptions WHERE endpoint_hash = ?");
    $st->bind_param('s', $hash);
    $st->execute();
    echo json_encode(['ok' => true]);
    exit;
}

$p256dh = (string)($sub['keys']['p256dh'] ?? '');
$auth   = (string)($sub['keys']['auth'] ?? '');
if ($p256dh === '' || $auth === '' || strlen($p256dh) > 200 || strlen($auth) > 100) {
    echo json_encode(['ok' => false, 'error' => 'bad keys']);
    exit;
}
$uid = (int)$_SESSION['user_id'];
// One browser = one row; if another user logs in on the same PC, it moves to them.
$st = $mysqli->prepare("INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth) VALUES (?,?,?,?,?)
                        ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth)");
$st->bind_param('issss', $uid, $endpoint, $hash, $p256dh, $auth);
$st->execute();
echo json_encode(['ok' => true]);

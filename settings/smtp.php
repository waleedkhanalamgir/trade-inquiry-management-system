<?php
$pageTitle = 'Email Settings';
$settingActive = 'smtp';
require_once __DIR__ . '/../includes/settings_header.php';

$errors = [];

$keys = ['smtp_from', 'smtp_from_name'];
$stored = [];
$r = $mysqli->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('" . implode("','", $keys) . "')");
if ($r) {
    while ($row = $r->fetch_assoc()) {
        $stored[$row['setting_key']] = $row['setting_value'];
    }
}

$value = [
    'smtp_from'      => $stored['smtp_from']      ?? SMTP_FROM,
    'smtp_from_name' => $stored['smtp_from_name'] ?? SMTP_FROM_NAME,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (isset($_POST['send_test'])) {
        require_once __DIR__ . '/../includes/mailer.php';
        $me = current_user();
        $ok = send_smtp_email($me['email'], 'Trade IMS - Test Email', "This is a test email from your Inquiry Management System.\n\nIf you received this, outgoing mail is working correctly.");
        if ($ok) {
            flash_set('Test email sent to ' . $me['email'] . '. Check the inbox (and spam folder).');
        } else {
            flash_set('Test email failed: ' . ($GLOBALS['smtp_last_error'] ?? 'unknown error'), 'error');
        }
        header('Location: ' . APP_URL . '/settings/smtp.php');
        exit;
    }

    $from     = trim($_POST['smtp_from'] ?? '');
    $fromName = trim($_POST['smtp_from_name'] ?? '');

    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid "From" email address is required.';
    if ($fromName === '') $errors[] = 'From name is required.';

    if (empty($errors)) {
        $save = ['smtp_from' => $from, 'smtp_from_name' => $fromName];

        $upsert = $mysqli->prepare(
            "INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        foreach ($save as $k => $v) {
            $upsert->bind_param('ss', $k, $v);
            $upsert->execute();
        }

        flash_set('Email settings saved.');
        header('Location: ' . APP_URL . '/settings/smtp.php');
        exit;
    }
}
?>
<h1>Email Settings</h1>
<p>Outgoing mail (RFQ emails, notifications, reminders) is sent through this server's own mail system (PHP's <code>mail()</code> function) - there is no separate mail server to configure. Set the address and name it should send from below.</p>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" style="max-width:600px;">
    <?= csrf_field() ?>

    <label for="smtp_from">From Email <span class="req">*</span></label>
    <input type="email" name="smtp_from" id="smtp_from" value="<?= h($_POST['smtp_from'] ?? $value['smtp_from']) ?>" placeholder="no-reply@yourdomain.com" required>

    <label for="smtp_from_name">From Name <span class="req">*</span></label>
    <input type="text" name="smtp_from_name" id="smtp_from_name" value="<?= h($_POST['smtp_from_name'] ?? $value['smtp_from_name']) ?>" placeholder="Trade IMS" required>

    <button class="btn" type="submit">Save Email Settings</button>
    <a href="<?= APP_URL ?>/settings/index.php" class="btn btn-secondary" style="margin-left:6px;">Back</a>
</form>

<div class="card" style="max-width:600px; margin-top:20px;">
    <h2 style="margin-top:0;">Send a Test Email</h2>
    <p class="text-muted">Sends a test message to your own account email (<?= h(current_user()['email']) ?>) to confirm this server can actually deliver mail. Save your changes first if you just updated them.</p>
    <form method="post">
        <?= csrf_field() ?>
        <button class="btn btn-outline" type="submit" name="send_test" value="1">Send Test Email</button>
    </form>
</div>

<?php require_once __DIR__ . '/../includes/settings_footer.php'; ?>

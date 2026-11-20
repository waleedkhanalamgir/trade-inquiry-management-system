<?php
$pageTitle = 'Settings';
$settingActive = 'home';
require_once __DIR__ . '/../includes/settings_header.php';

$totalUsers = (int)$mysqli->query("SELECT COUNT(*) c FROM users")->fetch_assoc()['c'];
$activeUsers = (int)$mysqli->query("SELECT COUNT(*) c FROM users WHERE is_active = 1")->fetch_assoc()['c'];
$totalTemplates = (int)$mysqli->query("SELECT COUNT(*) c FROM notification_templates")->fetch_assoc()['c'];
?>
<h1>Settings</h1>
<p>Manage system users and notification templates.</p>

<div class="stat-grid" style="margin-top:8px;">
    <div class="stat-box"><div class="num"><?= $totalUsers ?></div><div class="label">Total Users</div></div>
    <div class="stat-box"><div class="num"><?= $activeUsers ?></div><div class="label">Active Users</div></div>
    <div class="stat-box"><div class="num"><?= $totalTemplates ?></div><div class="label">Notification Templates</div></div>
</div>

<div class="settings-cards">
    
    <a class="card settings-card" href="<?= APP_URL ?>/settings/smtp.php">
        <h2>Email</h2>
        <p>Set the From address/name used for RFQ emails, notifications, and reminders, and send a test email.</p>
        <span class="btn btn-sm">Email Settings</span>
    </a>
    <a class="card settings-card" href="<?= APP_URL ?>/users/manage.php">
        <h2>Users</h2>
        <p>Add, edit, or deactivate system users and assign roles (admin / staff).</p>
        <span class="btn btn-sm">Manage Users</span>
    </a>
    <a class="card settings-card" href="<?= APP_URL ?>/notifications/manage.php">
        <h2>Notification Templates</h2>
        <p>Edit the email and in-app notification templates used by the reminder engine.</p>
        <span class="btn btn-sm">Manage Templates</span>
    </a>
</div>

<?php require_once __DIR__ . '/../includes/settings_footer.php'; ?>
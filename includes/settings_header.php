<?php
if (!isset($settingActive)) { $settingActive = 'home'; }
require_once __DIR__ . '/header.php';
require_admin();
?>
<div class="settings-layout">
    <aside class="settings-sidebar">
        <nav>
            <a href="<?= APP_URL ?>/settings/index.php" class="settings-link <?= $settingActive === 'home' ? 'active' : '' ?>">Overview</a>
            
            <a href="<?= APP_URL ?>/settings/smtp.php" class="settings-link <?= $settingActive === 'smtp' ? 'active' : '' ?>">Email</a>
            <a href="<?= APP_URL ?>/users/manage.php" class="settings-link <?= $settingActive === 'users' ? 'active' : '' ?>">Users</a>
            <a href="<?= APP_URL ?>/notifications/manage.php" class="settings-link <?= $settingActive === 'templates' ? 'active' : '' ?>">Notification Templates</a>
        </nav>
    </aside>
    <div class="settings-content">

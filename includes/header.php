<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/workflow.php';
require_once __DIR__ . '/webpush.php';
require_login();
$me = current_user();
$unread = unread_notification_count($mysqli, $me['id']);
$flash = flash_get();

$currentFile = basename($_SERVER['PHP_SELF']);
$currentDir  = basename(dirname($_SERVER['PHP_SELF']));
$isDashboard = $currentDir === '' || in_array($currentFile, ['index.php', 'dashboard.php'], true);
$isSettings  = in_array($currentDir, ['settings', 'users'], true) || ($currentDir === 'notifications' && $currentFile === 'manage.php');

$navItems = [];
$navItems[] = ['href' => APP_URL . '/dashboard.php', 'key' => 'dashboard', 'label' => 'Dashboard', 'active' => $isDashboard, 'perm' => null, 'svg' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>'];
$navItems[] = ['href' => APP_URL . '/inquiries/list.php', 'key' => 'inquiries', 'label' => 'Inquiries', 'active' => $currentDir === 'inquiries', 'perm' => null, 'svg' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>'];
$navItems[] = ['href' => APP_URL . '/customers/index.php', 'key' => 'customers', 'label' => 'Customers', 'active' => $currentDir === 'customers', 'perm' => 'customers_view', 'svg' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'];
$navItems[] = ['href' => APP_URL . '/suppliers/index.php', 'key' => 'suppliers', 'label' => 'Suppliers', 'active' => $currentDir === 'suppliers', 'perm' => 'suppliers_view', 'svg' => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>'];
$navItems[] = ['href' => APP_URL . '/items/index.php', 'key' => 'items', 'label' => 'Items', 'active' => $currentDir === 'items', 'perm' => 'items_view', 'svg' => '<line x1="12" y1="2" x2="12" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'];
$navItems[] = ['href' => APP_URL . '/quotations/index.php', 'key' => 'quotations', 'label' => 'Quotations', 'active' => $currentDir === 'quotations', 'perm' => 'quotes_view', 'svg' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>'];
$navItems[] = ['href' => APP_URL . '/costing/index.php', 'key' => 'costing', 'label' => 'Costing', 'active' => $currentDir === 'costing', 'perm' => 'costing_view', 'svg' => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'];
$navItems[] = ['href' => APP_URL . '/reports/index.php', 'key' => 'reports', 'label' => 'Reports', 'active' => $currentDir === 'reports', 'perm' => 'reports_view', 'svg' => '<path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'];
$navItems[] = ['href' => APP_URL . '/help.php', 'key' => 'help', 'label' => 'Workflow Guide', 'active' => $currentFile === 'help.php', 'perm' => null, 'svg' => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/>'];

$visibleNav = array_filter($navItems, fn($item) => ($item['perm'] === null || can($item['perm'])) && (empty($item['admin_only']) || is_admin()));

$initials = '';
foreach (preg_split('/\s+/', trim($me['name'])) as $part) {
    if ($part !== '' && strlen($initials) < 2) {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
$initials = $initials !== '' ? $initials : '?';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= isset($pageTitle) ? h($pageTitle) . ' - ' : '' ?>Trade IMS</title>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/style.css">
<script src="<?= APP_URL ?>/assets/search.js" defer></script>
<script src="<?= APP_URL ?>/assets/modal.js" defer></script>
<script src="<?= APP_URL ?>/assets/picker-filter.js" defer></script>
<script src="<?= APP_URL ?>/assets/push.js" defer></script>
<style>#pushToggle.push-on{color:var(--primary,#2563eb);} #pushToggle .push-slash{display:inline;} #pushToggle.push-on .push-slash{display:none;}</style>
<script>
(function () {
    try {
        var t = localStorage.getItem('ims-theme');
        if (t === 'dark' || t === 'light') {
            document.documentElement.setAttribute('data-theme', t);
        }
    } catch (e) {}
})();
</script>
</head>
<body<?= is_embed() ? ' class="embed"' : '' ?>>
<?php if (is_embed()): ?>
<style>
    body.embed .topbar, body.embed .footer { display:none !important; }
    body.embed main.container { margin:12px auto; padding:0 16px; }
    body.embed .view-header .btn[href*="index.php"] { display:none; }
</style>
<?php endif; ?>
<header class="topbar" id="topbar">
    <div class="topbar-container">
        <!-- Brand / Logo -->
        <a class="brand" href="<?= APP_URL ?>/dashboard.php">
            <span class="brand-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg>
            </span>
            <span class="brand-text">Trade<span class="brand-accent">IMS</span></span>
        </a>

        <!-- Menu toggle (small screens) -->
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Toggle menu" aria-expanded="false">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>

        <!-- Main Navigation -->
        <nav class="main-nav" id="mainNav">
            <?php foreach ($visibleNav as $item): ?>
                <a href="<?= $item['href'] ?>" class="nav-link <?= $item['active'] ? 'active' : '' ?>">
                    <svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $item['svg'] ?></svg>
                    <span><?= h($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
            </nav>

        <!-- Right Action Controls -->
        <div class="topbar-actions">
            <!-- Theme Toggle -->
            <button type="button" class="icon-btn theme-toggle" id="themeToggle" aria-label="Toggle dark mode">
                <svg class="icon-sun" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
                <svg class="icon-moon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
            </button>

            <!-- Desktop alerts (Web Push) on/off for this PC -->
            <?php $pushVapid = push_vapid($mysqli); if ($pushVapid): ?>
            <button type="button" id="pushToggle" class="icon-btn" style="display:none;"
                    data-sw="<?= APP_URL ?>/sw.js" data-save="<?= APP_URL ?>/push/subscribe.php"
                    data-key="<?= h($pushVapid['public_key']) ?>" data-csrf="<?= h(csrf_token()) ?>">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/><path class="push-slash" d="M3 3l18 18"/></svg>
            </button>
            <?php endif; ?>

            <!-- Notifications Toggle -->
            <a href="<?= APP_URL ?>/notifications.php" class="icon-btn" aria-label="Notifications">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                <?php if ($unread): ?>
                    <span class="badge"><?= $unread > 99 ? '99+' : $unread ?></span>
                <?php endif; ?>
            </a>

            <div class="divider"></div>

            <!-- Profile Menu Dropdown -->
            <div class="user-menu" id="userMenu">
                <button type="button" class="user-trigger" id="userTrigger" aria-haspopup="true" aria-expanded="false">
                    <span class="avatar"><?= h($initials) ?></span>
                    <span class="user-meta">
                        <span class="user-name"><?= h($me['name']) ?></span>
                        <span class="user-role"><?= h(role_label($me['role'])) ?></span>
                    </span>
                    <svg class="chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>
                </button>

                <div class="dropdown-panel" role="menu">
                    <div class="dropdown-header">
                        <div class="user-info">
                            <span class="dn"><?= h($me['name']) ?></span>
                            <span class="de"><?= h($me['email']) ?></span>
                        </div>
                    </div>
                    <div class="dropdown-body">
                        <a href="<?= APP_URL ?>/notifications.php" role="menuitem" class="dropdown-item">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                            <span>Notifications</span>
                            <?php if ($unread): ?><span class="badge-pill"><?= $unread ?></span><?php endif; ?>
                        </a>
                        <a href="<?= APP_URL ?>/account.php" role="menuitem" class="dropdown-item">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
                            <span>My Account</span>
                        </a>
                        <?php if (can('settings_manage')): ?>
                            <a href="<?= APP_URL ?>/settings/index.php" role="menuitem" class="dropdown-item">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                                <span>Settings</span>
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="dropdown-footer">
                        <a href="<?= APP_URL ?>/logout.php" role="menuitem" class="dropdown-item danger">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                            <span>Log Out</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</header>
<main class="container <?= !empty($wideLayout) ? 'container-wide' : '' ?>">
<?php if ($flash): ?>
    <div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var themeToggle = document.getElementById('themeToggle');
    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            var root = document.documentElement;
            var current = root.getAttribute('data-theme');
            var isDark = current ? current === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
            var next = isDark ? 'light' : 'dark';
            root.setAttribute('data-theme', next);
            try { localStorage.setItem('ims-theme', next); } catch (e) {}
        });
    }

    var menu = document.getElementById('userMenu');
    var trigger = document.getElementById('userTrigger');
    if (!menu || !trigger) return;
    trigger.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = menu.classList.toggle('open');
        trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('click', function (e) {
        if (!menu.contains(e.target)) {
            menu.classList.remove('open');
            trigger.setAttribute('aria-expanded', 'false');
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            menu.classList.remove('open');
            trigger.setAttribute('aria-expanded', 'false');
        }
    });

    var navToggle = document.getElementById('menuToggle');
    var topbar = document.getElementById('topbar');
    var mainNav = document.getElementById('mainNav');
    if (navToggle && topbar && mainNav) {
        function closeNav() {
            topbar.classList.remove('nav-open');
            navToggle.setAttribute('aria-expanded', 'false');
        }
        navToggle.addEventListener('click', function (e) {
            e.stopPropagation();
            var open = topbar.classList.toggle('nav-open');
            navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        mainNav.addEventListener('click', function (e) {
            if (e.target.closest('.nav-link')) closeNav();
        });
        document.addEventListener('click', function (e) {
            if (!topbar.contains(e.target)) closeNav();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeNav();
        });
    }
});
</script>
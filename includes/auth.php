<?php
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    // Long-running forms (multi-item inquiries, costing, quotations) can take
    // staff well over the server's default 24-minute session lifetime to fill
    // in, which silently expires the session and makes the CSRF token on the
    // page stop matching. Keep sessions - and their cookie - alive for 8 hours
    // of inactivity so that doesn't happen.
    $sessionLifetime = 8 * 60 * 60;
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    session_set_cookie_params(['lifetime' => $sessionLifetime, 'path' => '/']);
    session_start();
}

function is_logged_in(): bool {
    return isset($_SESSION['user_id']);
}

function current_user(): ?array {
    if (!is_logged_in()) return null;
    return [
        'id'    => $_SESSION['user_id'],
        'name'  => $_SESSION['user_name'],
        'email' => $_SESSION['user_email'],
        'role'  => $_SESSION['user_role'],
    ];
}

function is_admin(): bool {
    return is_logged_in() && $_SESSION['user_role'] === 'admin';
}

function require_login(): void {
    if (!is_logged_in()) {
        header('Location: ' . APP_URL . '/login.php');
        exit;
    }
}

function require_admin(): void {
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        die('Access denied. This page is restricted to administrators.');
    }
}

/* ---------------------------------------------------------------
 * Role / permission helpers
 * Roles: admin, staff
 * ------------------------------------------------------------- */
function user_has_role(array|string $roles): bool {
    if (!is_logged_in()) return false;
    $allowed = is_array($roles) ? $roles : [$roles];
    return in_array($_SESSION['user_role'], $allowed, true);
}

function role_label(string $role): string {
    $labels = [
        'admin' => 'Admin',
        'staff' => 'Staff',
    ];
    return $labels[$role] ?? ucfirst($role);
}

/**
 * Central permission map. A permission may be granted to any subset
 * of roles. Staff get every operational module; only admins manage
 * users and settings. Tweak here to change module access across the app.
 */
function PERMISSIONS(): array {
    return [
        'inquiry_view_all'         => ['admin'],                 // staff see only their assigned
        'inquiry_pool_view'        => ['admin'],                 // general pool: unassigned + other users' inquiries
        'inquiry_create'           => ['admin'],                 // section 1: admin only
        'inquiry_edit'             => ['admin'],                 // staff may only cancel, with a reason
        'inquiry_items_add'        => ['admin', 'staff'],        // add line items to an open inquiry
        'inquiry_items_manage'     => ['admin'],                 // remove line items from an inquiry - admin only
        'inquiry_assign'           => ['admin'],                 // section 2: admin only
        'inquiry_sub_assign'       => ['admin'],                 // hand an inquiry over to another user - admin only
        'inquiry_buyer_details'    => ['admin'],                 // buyer contact name / email / phone on the inquiry form
        'inquiry_receiving_date'   => ['admin'],                 // the original inquiry receiving date
        'customer_identity'        => ['admin'],                 // customer / client name across every screen (staff never see it)
        'inquiry_staff_actions'    => ['admin', 'staff'],        // start/complete work, submit offer, tracking, complete
        'inquiry_pricing'          => ['admin'],                 // section 6/7: pricing authorized by admin only
        'inquiry_cancel'           => ['admin'],                 // admin cancels any inquiry, reason required
        'inquiry_cancel_request'   => ['staff'],                 // staff ask the admin to cancel, with a reason
        'inquiry_delete'           => ['admin'],                 // permanently remove an inquiry and its records - admin only
        'inquiry_reopen'           => ['admin'],
        'inquiry_clarify'          => ['admin'],
        'inquiry_dispatch'         => ['admin', 'staff'],

        'customers_view'    => ['admin'],                        // client identities are admin-only
        'customers_manage'  => ['admin'],
        'customers_delete'  => ['admin'],                        // permanently remove a customer record - admin only

        'suppliers_view'    => ['admin', 'staff'],
        'suppliers_manage'  => ['admin', 'staff'],

        'items_view'        => ['admin', 'staff'],
        'items_manage'      => ['admin', 'staff'],

        'rfqs_view'         => ['admin', 'staff'],
        'rfqs_manage'       => ['admin', 'staff'],

        'supplier_quotes_view'   => ['admin', 'staff'],
        'supplier_quotes_manage' => ['admin', 'staff'],

        'quotes_view'       => ['admin', 'staff'],
        'quotes_manage'     => ['admin', 'staff'],

        'costing_view'      => ['admin', 'staff'],
        'costing_manage'    => ['admin', 'staff'],

        'reports_view'      => ['admin', 'staff'],

        'users_manage'      => ['admin'],
        'settings_manage'   => ['admin'],
    ];
}

function can(string $permission): bool {
    if (!is_logged_in()) return false;
    $map = PERMISSIONS();
    if (!isset($map[$permission])) return false;
    return in_array($_SESSION['user_role'], $map[$permission], true);
}

function require_can(string $permission): void {
    require_login();
    if (!can($permission)) {
        http_response_code(403);
        die('Access denied. You do not have permission for this module.');
    }
}

function login_user(array $user): void {
    session_regenerate_id(true);
    $_SESSION['user_id']    = $user['id'];
    $_SESSION['user_name']  = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role']  = $user['role'];
}

function logout_user(): void {
    $_SESSION = [];
    session_destroy();
}

/** Simple CSRF token helpers */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

function verify_csrf(): void {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        // Instead of a dead-end error page, send the user back to the same
        // page with a friendly notice. The page reloads with a fresh, valid
        // token already in the form, so they can just try again.
        if (function_exists('flash_set')) {
            flash_set('That took a bit long and the page needs a refresh - please try again.', 'error');
        }
        $back = $_SERVER['REQUEST_URI'] ?? (defined('APP_URL') ? APP_URL . '/dashboard.php' : '/');
        header('Location: ' . $back);
        exit;
    }
}

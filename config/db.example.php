<?php
define('APP_TIMEZONE', 'Asia/Karachi');
date_default_timezone_set(APP_TIMEZONE);

// Always stack an explicit output buffer on top of the implicit php.ini one.
// header.php prints before the POST logic, and large logged-in pages overflow
// the default 4096-byte buffers, which flushes output to the SAPI and makes
// header('Location: ...') failures. Chunk 0 = never auto-flush: everything is
// held until the script ends, then sent all at once so redirects always work.
ob_start(null, 0);

/**
 * Database connection.
 * Copy this file to db.php and update the credentials to match your server.
 */
define('DB_HOST', 'localhost');
define('DB_NAME', 'ims_db');
define('DB_USER', 'your_db_user');
define('DB_PASS', 'your_db_password');

// Fallback base URL (no trailing slash), used until a value is stored in the
// app_settings table (Settings > General). This is the ONE place to change the
// domain if you are not using the in-app setting.
define('BASE_URL_DEFAULT', 'http://localhost:8000');

// SMTP Configuration (swap these for your mail server)
define('SMTP_HOST', 'localhost');
define('SMTP_PORT', 587);
define('SMTP_USER', 'you@example.com');
define('SMTP_PASS', 'your_smtp_password');
define('SMTP_FROM', 'you@example.com');
define('SMTP_FROM_NAME', 'Inquiry Management System');

// Office working hours (section 6 of the proposal)
define('WORK_START_MON_FRI', '09:00');
define('WORK_END_MON_FRI',   '17:30');
define('WORK_START_SAT',     '09:00');
define('WORK_END_SAT',       '13:30');

// Deadline thresholds in hours (section 5)
define('DEADLINE_YELLOW_HOURS', 72);
define('DEADLINE_RED_HOURS', 48);

$mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($mysqli->connect_error) {
    die('Database connection failed: ' . $mysqli->connect_error);
}
$mysqli->set_charset('utf8mb4');

try {
    $mysqli->query("SET time_zone = '" . date('P') . "'");
} catch (mysqli_sql_exception $e) {
    error_log('Could not set MySQL time zone: ' . $e->getMessage());
}

// Self-heal: app_settings must always exist for the Base URL / Email (SMTP)
// settings pages to work. Older databases created before this table was
// added to schema.sql won't have it - create it here rather than fatal-erroring
// every time one of those pages runs a query against it. Wrapped in try/catch
// since this runs on every page load - a permissions issue here must not take
// the whole app down (mysqli throws exceptions by default on PHP 8.1+).
try {
    $mysqli->query("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key    VARCHAR(50) NOT NULL,
        setting_value  VARCHAR(255) NOT NULL,
        updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (setting_key)
    ) ENGINE=InnoDB");
} catch (mysqli_sql_exception $e) {
    error_log('Could not ensure app_settings table exists: ' . $e->getMessage());
}

// Email/notification sent to admins when staff ask for a price.
try {
    $mysqli->query("INSERT INTO notification_templates (code, subject, body)
        SELECT 'price_requested', 'Price requested: {system_ref_no}',
               'Hello {user_name},\n\n{staff_name} has asked for an admin price on inquiry {system_ref_no}. It is now waiting for pricing.'
        WHERE NOT EXISTS (SELECT 1 FROM notification_templates WHERE code = 'price_requested')");
} catch (mysqli_sql_exception $e) {
    error_log('Could not add the price_requested template: ' . $e->getMessage());
}

// Email/notification sent to admins when an inquiry is completed.
try {
    $mysqli->query("INSERT INTO notification_templates (code, subject, body)
        SELECT 'completed', 'Inquiry completed: {system_ref_no}',
               'Hello {user_name},\n\nInquiry {system_ref_no} - {inquiry_title} has been completed. Working time: {working_minutes}.'
        WHERE NOT EXISTS (SELECT 1 FROM notification_templates WHERE code = 'completed')");
} catch (mysqli_sql_exception $e) {
    error_log('Could not add the completed template: ' . $e->getMessage());
}

// Cancellation requests from staff, and the admin's answer.
try {
    $mysqli->query("INSERT INTO notification_templates (code, subject, body)
        SELECT 'cancel_requested', 'Cancellation requested: {system_ref_no}',
               'Hello {user_name},\n\n{staff_name} has asked to cancel inquiry {system_ref_no}.\n\nReason: {reason}\n\nOpen the inquiry to approve or reject the request.'
        WHERE NOT EXISTS (SELECT 1 FROM notification_templates WHERE code = 'cancel_requested')");
    $mysqli->query("INSERT INTO notification_templates (code, subject, body)
        SELECT 'cancel_rejected', 'Cancellation not approved: {system_ref_no}',
               'Hello {user_name},\n\nYour request to cancel inquiry {system_ref_no} was not approved by {staff_name}. Please continue working on it.'
        WHERE NOT EXISTS (SELECT 1 FROM notification_templates WHERE code = 'cancel_rejected')");
} catch (mysqli_sql_exception $e) {
    error_log('Could not add the cancellation request templates: ' . $e->getMessage());
}

// Sent to assigned staff when an admin marks an inquiry Not Completed by user.
try {
    $mysqli->query("INSERT INTO notification_templates (code, subject, body)
        SELECT 'not_completed', 'Not completed by user: {system_ref_no}',
               'Hello {user_name},\n\n{staff_name} has marked inquiry {system_ref_no} as Not Completed by user.\n\nReason: {reason}'
        WHERE NOT EXISTS (SELECT 1 FROM notification_templates WHERE code = 'not_completed')");
} catch (mysqli_sql_exception $e) {
    error_log('Could not add the not_completed template: ' . $e->getMessage());
}

// Extra attachments. The first file of a record stays in its original path
// column; files two to five are stored here.
try {
    $mysqli->query("CREATE TABLE IF NOT EXISTS file_attachments (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        entity_type   VARCHAR(30) NOT NULL,
        entity_id     INT NOT NULL,
        file_path     VARCHAR(255) NOT NULL,
        original_name VARCHAR(255) NULL,
        uploaded_by   INT NULL,
        created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_fa_entity (entity_type, entity_id)
    ) ENGINE=InnoDB");
} catch (mysqli_sql_exception $e) {
    error_log('Could not ensure file_attachments table exists: ' . $e->getMessage());
}

// Message attachments keep their first file on the note itself. Databases set
// up before this column was added get it here, so posting a file cannot fatal.
try {
    $hasAttachmentCol = $mysqli->query("SHOW COLUMNS FROM inquiry_notes LIKE 'attachment_path'");
    if ($hasAttachmentCol && $hasAttachmentCol->num_rows === 0) {
        $mysqli->query("ALTER TABLE inquiry_notes ADD COLUMN attachment_path VARCHAR(255) NULL");
    }
} catch (mysqli_sql_exception $e) {
    error_log('Could not add inquiry_notes.attachment_path: ' . $e->getMessage());
}

// Multi-assignment support: allow an inquiry to be assigned to multiple users.
try {
    $mysqli->query("CREATE TABLE IF NOT EXISTS inquiry_assignments (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        inquiry_id  INT NOT NULL,
        user_id     INT NOT NULL,
        assigned_by INT NULL,
        assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_inquiry_user (inquiry_id, user_id),
        KEY idx_ia_inquiry (inquiry_id),
        KEY idx_ia_user (user_id)
    ) ENGINE=InnoDB");
} catch (mysqli_sql_exception $e) {
    error_log('Could not ensure inquiry_assignments table exists: ' . $e->getMessage());
}
// Backfill existing single assignments into the new table
try {
    $mysqli->query("INSERT IGNORE INTO inquiry_assignments (inquiry_id, user_id, assigned_at)
                     SELECT id, assigned_to, COALESCE(assigned_date, NOW()) FROM inquiries
                     WHERE assigned_to IS NOT NULL AND assigned_to <> 0");
} catch (mysqli_sql_exception $e) {
    error_log('Could not backfill inquiry_assignments: ' . $e->getMessage());
}

// Self-heal: add-only columns from recent features (Users > Designation,
// Supplier type, RFQ email tracking / send method) that a database won't
// have if its migration script wasn't run yet - this is exactly what caused
// "Mark as Sent" to crash with a blank page on a database that predated the
// feature. Each check is one cheap INFORMATION_SCHEMA lookup, and everything
// here is purely additive (new nullable/defaulted columns) - nothing is ever
// renamed or dropped automatically, since that's a bigger structural change
// (see sql/migration_form_review.sql for the costings rebuild) that should
// stay a deliberate, explicit migration rather than something silently
// applied on page load.
function ims_ensure_column(mysqli $mysqli, string $table, string $column, string $definition): void {
    try {
        $check = $mysqli->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $check->bind_param('ss', $table, $column);
        $check->execute();
        if ($check->get_result()->num_rows > 0) return;
        $mysqli->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    } catch (mysqli_sql_exception $e) {
        error_log("Could not ensure column $table.$column exists: " . $e->getMessage());
    }
}
// inquiries.status must accept 'Not Completed by user' (admin-set status).
try {
    $st = $mysqli->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inquiries' AND COLUMN_NAME = 'status'")->fetch_assoc();
    if ($st && strtolower($st['DATA_TYPE']) === 'enum') {
        $mysqli->query("ALTER TABLE inquiries MODIFY status VARCHAR(50) NOT NULL DEFAULT 'Inquiry Received'");
    }
} catch (mysqli_sql_exception $e) {
    error_log('Could not widen inquiries.status: ' . $e->getMessage());
}
ims_ensure_column($mysqli, 'users', 'designation', "VARCHAR(150) NULL AFTER role");
ims_ensure_column($mysqli, 'suppliers', 'supplier_type', "ENUM('Trading Supplier','Principal/Manufacturer') NOT NULL DEFAULT 'Trading Supplier' AFTER name");
ims_ensure_column($mysqli, 'rfqs', 'emailed_at', "DATETIME NULL AFTER status");
ims_ensure_column($mysqli, 'rfqs', 'send_method', "ENUM('Portal','PortalPersonal','Manual') NULL AFTER emailed_at");
ims_ensure_column($mysqli, 'rfqs', 'manual_send_note', "TEXT NULL AFTER send_method");
// Supplier-quote provenance and the cost/margin link on customer quotation
// lines. Without these the RFQ -> quote -> costing -> quotation chain cannot
// trace a selling price back to the supplier price behind it, and the pages
// that read them would fatal on an un-migrated database. Additive only.
ims_ensure_column($mysqli, 'supplier_quotations', 'technical_compliance', "TEXT NULL AFTER notes");
ims_ensure_column($mysqli, 'supplier_quotations', 'quote_source', "ENUM('Written','Email','Phone','Verbal','Portal') NULL AFTER notes");
ims_ensure_column($mysqli, 'supplier_quotations', 'is_awarded', "TINYINT(1) NOT NULL DEFAULT 0 AFTER quote_source");
ims_ensure_column($mysqli, 'supplier_quotations', 'quoted_by', "INT NULL AFTER is_awarded");
ims_ensure_column($mysqli, 'supplier_quotations', 'attachment_path', "VARCHAR(255) NULL");
ims_ensure_column($mysqli, 'supplier_quotations', 'supplier_name', "VARCHAR(150) NULL AFTER supplier_id");
ims_ensure_column($mysqli, 'supplier_quotations', 'unit', "VARCHAR(30) NULL AFTER quantity");
// Manual supplier quotations store the typed supplier name. Older schemas
// required supplier_id, so relax it when no supplier master record is chosen.
try {
    $supColRes = $mysqli->query("SELECT IS_NULLABLE, COLUMN_TYPE FROM information_schema.COLUMNS
                                  WHERE TABLE_SCHEMA = DATABASE()
                                    AND TABLE_NAME = 'supplier_quotations'
                                    AND COLUMN_NAME = 'supplier_id'");
    $supCol = $supColRes ? $supColRes->fetch_assoc() : null;
    if ($supCol && strtoupper((string)$supCol['IS_NULLABLE']) === 'NO') {
        $supType = preg_replace('/[^a-zA-Z0-9() ]/', '', (string)$supCol['COLUMN_TYPE']);
        $mysqli->query("ALTER TABLE supplier_quotations MODIFY COLUMN supplier_id " . $supType . " NULL");
    }
} catch (mysqli_sql_exception $e) {
    error_log('Could not make supplier_quotations.supplier_id nullable: ' . $e->getMessage());
}
// Supplier quotations can now be recorded manually, without raising an RFQ.
// Older schemas declared rfq_id NOT NULL; relax it so those rows can exist.
try {
    $rfqColRes = $mysqli->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS
                                  WHERE TABLE_SCHEMA = DATABASE()
                                    AND TABLE_NAME = 'supplier_quotations'
                                    AND COLUMN_NAME = 'rfq_id'");
    $rfqCol = $rfqColRes ? $rfqColRes->fetch_assoc() : null;
    if ($rfqCol && strtoupper((string)$rfqCol['IS_NULLABLE']) === 'NO') {
        $mysqli->query("ALTER TABLE supplier_quotations MODIFY COLUMN rfq_id INT NULL");
    }
} catch (mysqli_sql_exception $e) {
    error_log('Could not make supplier_quotations.rfq_id nullable: ' . $e->getMessage());
}
// A customer quotation can be uploaded as a ready-made PDF instead of being
// built line by line. The stored path is what /download.php serves.
ims_ensure_column($mysqli, 'customer_quotations', 'attachment_path', "VARCHAR(255) NULL");
ims_ensure_column($mysqli, 'customer_quotations', 'courier_name', "VARCHAR(100) NULL");
// Free-text instructions the admin gives alongside the authorised price
// (validity, payment terms, discount limits, etc.).
ims_ensure_column($mysqli, 'inquiries', 'pricing_instructions', "TEXT NULL AFTER price_authorized_by");
// Unit the authorised price applies to (per Pc, per Meter, per Lot...).
// Admin-set price and message per product, shown on the supplier quotation table.
ims_ensure_column($mysqli, 'inquiry_items', 'admin_price', "DECIMAL(14,4) NULL");
// The same, kept per supplier quote so pricing one supplier never changes another.
ims_ensure_column($mysqli, 'supplier_quotations', 'admin_price', "DECIMAL(14,4) NULL");
ims_ensure_column($mysqli, 'supplier_quotations', 'admin_price_currency', "VARCHAR(10) NULL AFTER admin_price");
ims_ensure_column($mysqli, 'supplier_quotations', 'admin_message', "TEXT NULL AFTER admin_price_currency");
ims_ensure_column($mysqli, 'supplier_quotations', 'admin_attachment_path', "VARCHAR(255) NULL AFTER admin_message");
ims_ensure_column($mysqli, 'inquiry_items', 'admin_price_currency', "VARCHAR(10) NULL AFTER admin_price");
ims_ensure_column($mysqli, 'inquiry_items', 'admin_message', "TEXT NULL AFTER admin_price_currency");
// Set when a supplier quote changes after a price was asked for or set.
ims_ensure_column($mysqli, 'inquiries', 'new_quote_since_price', "TINYINT(1) NOT NULL DEFAULT 0");
// Staff ask for a cancellation; only an admin actually cancels.
ims_ensure_column($mysqli, 'inquiries', 'cancel_request_reason', "TEXT NULL");
ims_ensure_column($mysqli, 'inquiries', 'cancel_requested_by', "INT NULL");
ims_ensure_column($mysqli, 'inquiries', 'cancel_requested_at', "DATETIME NULL");
// Which staff member asked the admin for a price (useful when several are assigned).
ims_ensure_column($mysqli, 'inquiries', 'price_requested_by', "INT NULL");
ims_ensure_column($mysqli, 'inquiries', 'price_requested_at', "DATETIME NULL");
ims_ensure_column($mysqli, 'inquiries', 'authorized_price_unit', "VARCHAR(30) NULL AFTER authorized_price");
ims_ensure_column($mysqli, 'quotation_items', 'inquiry_item_id', "INT NULL AFTER amount");
ims_ensure_column($mysqli, 'quotation_items', 'supplier_quotation_id', "INT NULL AFTER inquiry_item_id");
ims_ensure_column($mysqli, 'quotation_items', 'cost_price', "DECIMAL(14,2) NULL AFTER supplier_quotation_id");
ims_ensure_column($mysqli, 'quotation_items', 'cost_currency', "VARCHAR(10) NULL AFTER cost_price");
ims_ensure_column($mysqli, 'quotation_items', 'cost_basis', "VARCHAR(10) NULL AFTER cost_currency");
ims_ensure_column($mysqli, 'quotation_items', 'margin_amount', "DECIMAL(14,2) NULL AFTER cost_basis");
ims_ensure_column($mysqli, 'quotation_items', 'margin_percent', "DECIMAL(8,2) NULL AFTER margin_amount");
try {
    $mysqli->query("ALTER TABLE supplier_quotations ADD KEY idx_sq_item_awarded (inquiry_item_id, is_awarded)");
} catch (mysqli_sql_exception $e) {
    // Duplicate-key name means the index is already there - nothing to do.
    if (!str_contains($e->getMessage(), 'Duplicate key name')) {
        error_log('Could not add idx_sq_item_awarded: ' . $e->getMessage());
    }
}
// send_method may already exist from before "PortalPersonal" was added as a
// choice - widen its ENUM unconditionally (a no-op if it's already correct).
try {
    $mysqli->query("ALTER TABLE rfqs MODIFY COLUMN send_method ENUM('Portal','PortalPersonal','Manual') NULL");
} catch (mysqli_sql_exception $e) {
    error_log('Could not widen rfqs.send_method: ' . $e->getMessage());
}

// Base URL of the app (no trailing slash) - used for all page links and emails.
// Comes from app_settings so a domain change is a one-place change; falls back
// to BASE_URL_DEFAULT until the admin saves a value in Settings > General.
$baseUrl = '';
$tbl = $mysqli->query("SHOW TABLES LIKE 'app_settings'");
if ($tbl && $tbl->num_rows > 0) {
    $r = $mysqli->query("SELECT setting_value FROM app_settings WHERE setting_key = 'base_url' LIMIT 1");
    if ($r && $row = $r->fetch_assoc()) {
        $candidate = rtrim(trim($row['setting_value']), '/');
        $parts = parse_url($candidate);
        if ($parts && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && !empty($parts['host'])) {
            $baseUrl = $candidate;
        }
    }
}
define('APP_URL', $baseUrl !== '' ? $baseUrl : BASE_URL_DEFAULT);

// Outgoing mail From address/name - values saved in Settings > Email
// (app_settings) override the SMTP_FROM* constants above, which remain the
// fallback defaults until configured. Mail is sent via PHP's mail().
$smtpSettings = [
    'from'      => SMTP_FROM,
    'from_name' => SMTP_FROM_NAME,
];
if ($tbl && $tbl->num_rows > 0) {
    $smtpRows = $mysqli->query("SELECT setting_key, setting_value FROM app_settings
                                 WHERE setting_key IN ('smtp_from','smtp_from_name')");
    if ($smtpRows) {
        $map = ['smtp_from' => 'from', 'smtp_from_name' => 'from_name'];
        while ($row = $smtpRows->fetch_assoc()) {
            if (isset($map[$row['setting_key']]) && $row['setting_value'] !== '') {
                $smtpSettings[$map[$row['setting_key']]] = $row['setting_value'];
            }
        }
    }
}

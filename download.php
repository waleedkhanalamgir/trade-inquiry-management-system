<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();
$me = current_user();

$kind      = $_GET['kind'] ?? '';
$file      = basename(trim($_GET['file'] ?? ''));
$inquiryId = (int)($_GET['inquiry_id'] ?? 0);
$quoteId   = (int)($_GET['quote_id'] ?? 0);
$messageId = (int)($_GET['message_id'] ?? 0);
$inline    = isset($_GET['inline']) && $_GET['inline'] === '1';

if (!in_array($kind, ['attachment', 'slip', 'supplier_quote', 'supplier_quote_admin', 'quotation', 'message'], true) || $file === '') {
    http_response_code(400);
    die('Bad request.');
}

// Resolve the stored path for the requested file (inquiries, quotations, supplier quotes, messages).
$filePath = null;
if ($kind === 'quotation') {
    if ($quoteId <= 0) { http_response_code(400); die('Bad request.'); }
    $stmt = $mysqli->prepare("SELECT inquiry_id, attachment_path FROM customer_quotations WHERE id = ?");
    $stmt->bind_param('i', $quoteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && $row['attachment_path']) {
        $inquiryId = (int)$row['inquiry_id'];
        $filePath  = $row['attachment_path'];
    }
} elseif ($kind === 'supplier_quote' || $kind === 'supplier_quote_admin') {
    if ($quoteId <= 0) { http_response_code(400); die('Bad request.'); }
    $col  = $kind === 'supplier_quote_admin' ? 'admin_attachment_path' : 'attachment_path';
    $stmt = $mysqli->prepare("SELECT inquiry_id, $col AS attachment_path FROM supplier_quotations WHERE id = ?");
    $stmt->bind_param('i', $quoteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && $row['attachment_path']) {
        $inquiryId = (int)$row['inquiry_id'];
        $filePath  = $row['attachment_path'];
    }
} elseif ($kind === 'message') {
    if ($messageId <= 0) { http_response_code(400); die('Bad request.'); }
    $stmt = $mysqli->prepare("SELECT inquiry_id, attachment_path FROM inquiry_notes WHERE id = ?");
    $stmt->bind_param('i', $messageId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && $row['attachment_path']) {
        $inquiryId = (int)$row['inquiry_id'];
        $filePath  = $row['attachment_path'];
    }
} elseif ($inquiryId <= 0) {
    http_response_code(400);
    die('Bad request.');
} elseif ($kind === 'attachment') {
    $stmt = $mysqli->prepare("SELECT attachment_path FROM inquiries WHERE id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && $row['attachment_path']) {
        $filePath = $row['attachment_path'];
    }
} else {
    $stmt = $mysqli->prepare("SELECT courier_slip_path FROM inquiries WHERE id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && $row['courier_slip_path']) {
        $filePath = $row['courier_slip_path'];
    } else {
        $stmt = $mysqli->prepare("SELECT courier_slip_path FROM customer_quotations WHERE inquiry_id = ? AND courier_slip_path IS NOT NULL ORDER BY id DESC LIMIT 1");
        $stmt->bind_param('i', $inquiryId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row && $row['courier_slip_path']) {
            $filePath = $row['courier_slip_path'];
        }
    }
}

if (!$filePath) {
    http_response_code(404);
    die('File not found.');
}

// Row-level access: admins (inquiry_view_all) may fetch any; staff only their assigned.
if (!can('inquiry_view_all') && !user_can_access_inquiry($mysqli, $me['id'], $inquiryId)) {
    http_response_code(403);
    die('You do not have access to this file.');
}

// Files two to five of a record live in file_attachments.
if (basename($filePath) !== $file) {
    if (in_array($kind, ['attachment', 'slip'], true)) {
        $entityId = $inquiryId;
    } elseif ($kind === 'message') {
        $entityId = $messageId;
    } else {
        $entityId = $quoteId;
    }
    $extra = $mysqli->prepare("SELECT file_path FROM file_attachments WHERE entity_type = ? AND entity_id = ?");
    $extra->bind_param('si', $kind, $entityId);
    $extra->execute();
    foreach ($extra->get_result()->fetch_all(MYSQLI_ASSOC) as $ex) {
        if (basename($ex['file_path']) === $file) $filePath = $ex['file_path'];
    }
}

// Reject a requested filename that does not match the recorded one.
if (basename($filePath) !== $file) {
    http_response_code(403);
    die('File mismatch.');
}

$root   = __DIR__;
$target = $root . '/' . ltrim($filePath, '/');
if (!is_string($target) || strpos(realpath($target), realpath($root . '/uploads') . DIRECTORY_SEPARATOR) !== 0 || !is_file($target)) {
    http_response_code(404);
    die('File not found.');
}

$finfo    = finfo_open(FILEINFO_MIME_TYPE);
$mime     = $finfo ? (finfo_file($finfo, $target) ?: 'application/octet-stream') : 'application/octet-stream';
$finfo && finfo_close($finfo);

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($target));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $file . '"');
header('X-Content-Type-Options: nosniff');
readfile($target);
exit;
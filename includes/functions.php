<?php
require_once __DIR__ . '/webpush.php';
require_once __DIR__ . '/../config/db.php';

/* Word, Excel, JPG or PDF only, per the inquiry attachment field spec. */
const INQUIRY_ATTACHMENT_EXTS = ['doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'pdf'];
const INQUIRY_ATTACHMENT_ACCEPT = '.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.pdf';
const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

/* ---------------------------------------------------------------
 * System reference number generator (staff-visible number)
 * The real/original inquiry number is kept separately and is
 * only ever shown to admins, so every inquiry gets a generated number.
 *
 * Uses the highest sequence in use rather than COUNT(*): deleting an
 * inquiry must never hand its number to the next one, which would make
 * two inquiries share a reference and break tracing.
 * ------------------------------------------------------------- */
function generate_system_ref(mysqli $mysqli): string {
    $year   = date('Y');
    $prefix = 'INQ-' . $year . '-';
    $seq    = 1;

    $res = $mysqli->query("SELECT system_ref_no FROM inquiries WHERE system_ref_no LIKE '" . $prefix . "%'");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $tail = substr((string)$row['system_ref_no'], strlen($prefix));
            if ($tail !== '' && ctype_digit($tail)) {
                $seq = max($seq, (int)$tail + 1);
            }
        }
    }

    for ($attempt = 0; $attempt < 1000; $attempt++, $seq++) {
        $candidate = sprintf('%s%04d', $prefix, $seq);
        $stmt = $mysqli->prepare("SELECT id FROM inquiries WHERE system_ref_no = ?");
        $stmt->bind_param('s', $candidate);
        $stmt->execute();
        if ($stmt->get_result()->num_rows === 0) {
            return $candidate;
        }
    }

    return sprintf('%s%04d', $prefix, random_int(1, 9999));
}

/**
 * Generic reference number generator for the numbered documents
 * (INQ / RFQ / QT / ORD). Retries with the next sequence in case of
 * a duplicate (rows deleted etc).
 */
function generate_ref(mysqli $mysqli, string $table, string $column, string $prefix): string {
    $year = date('Y');
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $res = $mysqli->query("SELECT $column AS ref FROM $table WHERE $column LIKE '" . $prefix . "-$year-%' ORDER BY id DESC LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        $seq = $row ? ((int)substr($row['ref'], -4)) + 1 : 1;
        $candidate = sprintf('%s-%s-%04d', $prefix, $year, $seq);
        $check = $mysqli->query("SELECT COUNT(*) c FROM $table WHERE $column = '$candidate'");
        if ($check && (int)$check->fetch_assoc()['c'] === 0) {
            return $candidate;
        }
    }
    return sprintf('%s-%s-%04d', $prefix, $year, random_int(1, 9999));
}

/* ---------------------------------------------------------------
 * Inquiry lifecycle statuses (first client document workflow)
 * 1 Inquiry Received -> 2 Assigned -> 3 Staff Processing ->
 * 4 Price Awaiting (work completed) -> 5 Priced (authorized price) ->
 * 6 Offer Submitted -> 7 Completed.
 * Plus two auxiliary statuses: Cancelled and Pending Clarification.
 * ------------------------------------------------------------- */
function inquiry_statuses(): array {
    return ['Inquiry Received', 'Assigned', 'Staff Processing', 'Price Awaiting', 'Priced', 'Offer Submitted', 'Completed', 'Cancelled', 'Pending Clarification', 'Not Completed by user'];
}

function is_terminal_status(string $status): bool {
    return in_array($status, ['Completed', 'Cancelled', 'Not Completed by user'], true);
}

function is_open_status(string $status): bool {
    return !is_terminal_status($status);
}

function status_class(string $status): string {
    $map = [
        'Inquiry Received'      => 'status-inquiry-received',
        'Assigned'              => 'status-assigned',
        'Staff Processing'      => 'status-staff-processing',
        'Price Awaiting'        => 'status-price-awaiting',
        'Priced'                => 'status-priced',
        'Offer Submitted'       => 'status-offer-submitted',
        'Completed'             => 'status-completed',
        'Cancelled'             => 'status-cancelled',
        'Pending Clarification' => 'status-pending-clarification',
        'Not Completed by user' => 'status-cancelled',
    ];
    $key = strtolower(str_replace(' ', '-', $status));
    return $map[$status] ?? 'status-' . $key;
}

function money(float|int|string|null $amount): string {
    if ($amount === null || $amount === '') return '-';
    return number_format((float)$amount, 2);
}

/**
 * Formats totals kept per currency, e.g. ['USD' => 1200, 'PKR' => 50000]
 * -> "USD 1,200.00 · PKR 50,000.00". Amounts in different currencies are
 * never added together. Returns $empty when there is nothing to show.
 */
function money_totals(array $byCurrency, string $sep = ' · ', string $empty = '-'): string {
    $parts = [];
    ksort($byCurrency);
    foreach ($byCurrency as $cur => $amt) {
        if ((float)$amt == 0.0) continue;
        $parts[] = ($cur !== '' ? $cur : 'USD') . ' ' . money((float)$amt);
    }
    return $parts ? implode($sep, $parts) : $empty;
}

/** Runs a query returning (k, cur, amt) rows and groups them as [k => [cur => amt]]. */
function money_totals_map(mysqli_result $res): array {
    $map = [];
    while ($r = $res->fetch_assoc()) {
        $cur = strtoupper(trim((string)$r['cur'])) ?: 'USD';
        $map[$r['k']][$cur] = ($map[$r['k']][$cur] ?? 0) + (float)$r['amt'];
    }
    return $map;
}

function customer_name(mysqli $mysqli, ?int $id): ?string {
    if (!$id) return null;
    $stmt = $mysqli->prepare("SELECT name FROM customers WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? $row['name'] : null;
}

/**
 * Customer / client name as it may be shown to the signed-in user.
 * Staff never see client identities (client rule) - admins do.
 */
function customer_label(?string $name): string {
    if (!can('customer_identity')) return '-';
    return $name !== null && $name !== '' ? $name : '-';
}

function supplier_name(mysqli $mysqli, ?int $id): ?string {
    if (!$id) return null;
    $stmt = $mysqli->prepare("SELECT name FROM suppliers WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? $row['name'] : null;
}

/**
 * Actually emails the RFQ to the supplier (not just an internal status
 * flag). Returns ['ok' => bool, 'error' => ?string]. Stamps rfqs.emailed_at
 * on success so the UI can show whether the supplier was really notified.
 */
function send_rfq_to_supplier(mysqli $mysqli, int $rfqId, string $identity = 'system'): array {
    $stmt = $mysqli->prepare("SELECT r.rfq_no, r.due_date, r.notes, r.created_by,
                                      COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title,
                                      s.name AS supplier_name, s.email AS supplier_email,
                                      u.name AS staff_name
                               FROM rfqs r
                               JOIN suppliers s ON s.id = r.supplier_id
                               LEFT JOIN inquiries i ON i.id = r.inquiry_id
                               LEFT JOIN users u ON u.id = r.created_by
                               WHERE r.id = ?");
    $stmt->bind_param('i', $rfqId);
    $stmt->execute();
    $rfq = $stmt->get_result()->fetch_assoc();
    if (!$rfq) return ['ok' => false, 'error' => 'RFQ not found.'];

    if (!$rfq['supplier_email']) {
        return ['ok' => false, 'error' => 'This supplier has no email address on file. Add one on the supplier record, or send the RFQ manually.'];
    }

    $itemsStmt = $mysqli->prepare("SELECT ii.item_name, ii.specification, ii.quantity, ii.unit, ii.required_make, ii.required_origin
                                    FROM rfq_items ri JOIN inquiry_items ii ON ii.id = ri.inquiry_item_id
                                    WHERE ri.rfq_id = ? ORDER BY ii.id ASC");
    $itemsStmt->bind_param('i', $rfqId);
    $itemsStmt->execute();
    $items = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $lines = [];
    $n = 1;
    foreach ($items as $it) {
        $qty = rtrim(rtrim(number_format((float)$it['quantity'], 3, '.', ''), '0'), '.');
        $line = $n . ". " . $it['item_name'] . " - Qty: " . $qty . ($it['unit'] ? ' ' . $it['unit'] : '');
        if ($it['specification']) $line .= "\n   Specification: " . $it['specification'];
        if ($it['required_make']) $line .= "\n   Required make: " . $it['required_make'];
        if ($it['required_origin']) $line .= "\n   Required origin: " . $it['required_origin'];
        $lines[] = $line;
        $n++;
    }

    // Whoever is clicking Send right now, not necessarily who originally
    // created the RFQ - the supplier's reply should reach the person
    // actually handling it today.
    $sender = current_user();
    $senderName = $sender['name'] ?? $rfq['staff_name'] ?: SMTP_FROM_NAME;

    $subject = 'Request for Quotation ' . $rfq['rfq_no'] . ' - ' . ($rfq['inquiry_title'] ?: $rfq['system_ref_no']);
    $body = "Dear " . $rfq['supplier_name'] . ",\n\n"
        . "We would like to request your best quotation for the following item(s):\n\n"
        . implode("\n\n", $lines) . "\n\n"
        . "RFQ Reference: " . $rfq['rfq_no'] . "\n"
        . ($rfq['due_date'] ? "Please respond by: " . date('d M Y', strtotime($rfq['due_date'])) . "\n" : '')
        . ($rfq['notes'] ? "\nAdditional notes:\n" . $rfq['notes'] . "\n" : '')
        . "\nKind regards,\n" . $senderName;

    require_once __DIR__ . '/mailer.php';

    if ($identity === 'personal' && !empty($sender['email'])) {
        // Send literally as the staff member's own login email - see the
        // caveat in mailer.php about SPF/DKIM before relying on this.
        $ok = send_smtp_email($rfq['supplier_email'], $subject, $body, null, null, $sender['email'], $senderName);
    } else {
        // Default: send as the configured system address, with the staff
        // member's email as Reply-To so replies still reach them directly.
        $ok = send_smtp_email($rfq['supplier_email'], $subject, $body, $sender['email'] ?? null, $senderName);
    }

    if (!$ok) {
        $detail = $GLOBALS['smtp_last_error'] ?? 'SMTP send failed.';
        return ['ok' => false, 'error' => $detail . ' Check Settings > Email, or notify the supplier manually.'];
    }

    $upd = $mysqli->prepare("UPDATE rfqs SET emailed_at = NOW() WHERE id = ?");
    $upd->bind_param('i', $rfqId);
    $upd->execute();

    return ['ok' => true, 'error' => null];
}

/**
 * Row-level inquiry scope for the requesting user.
 * Admins see all (inquiry_view_all); staff see inquiries assigned to them
 * (either via the legacy assigned_to column or via inquiry_assignments).
 */
function inquiry_scope(mysqli $mysqli): string {
    $me = current_user();
    if (can('inquiry_view_all')) return '1=1';
    $uid = (int)$me['id'];
    return '((i.assigned_to IS NOT NULL AND i.assigned_to <> 0 AND i.assigned_to = ' . $uid . ') OR EXISTS (SELECT 1 FROM inquiry_assignments ia WHERE ia.inquiry_id = i.id AND ia.user_id = ' . $uid . '))';
}

/**
 * Staff receive every in-app activity notification. Admins receive only these
 * two workflow events, and only they get them by email as well.
 */
function notification_allowed(string $type): bool {
    return in_array($type, ['price_requested', 'work_completed', 'completed'], true);
}

/** Notify every active administrator about an inquiry (in-app + email). */
function notify_admins(mysqli $mysqli, ?int $inquiryId, string $templateCode, array $vars, ?int $skipUserId = null): void {
    if (!notification_allowed($templateCode)) return;
    $res = $mysqli->query("SELECT id FROM users WHERE is_active = 1 AND role = 'admin'");
    while ($row = $res->fetch_assoc()) {
        $uid = (int)$row['id'];
        if ($skipUserId !== null && $uid === $skipUserId) continue;
        notify_user($mysqli, $uid, $inquiryId, $templateCode, $vars);
    }
}

/** Notify administrators about an inquiry, whatever permission called us. */
function notify_roles(mysqli $mysqli, string $permission, ?int $inquiryId, string $templateCode, array $vars): void {
    notify_admins($mysqli, $inquiryId, $templateCode, $vars);
}

/* ---------------------------------------------------------------
 * Deadline indicator (section 5): Normal / Yellow / Red
 * Red is meant to visually "blink" per client feedback - handled
 * with a CSS class (.deadline-red) in assets/style.css
 * ------------------------------------------------------------- */
function deadline_status(?string $deadline, ?string $status = null): array {
    // A closed inquiry no longer has a live deadline - never flag it red.
    if ($status !== null && is_terminal_status($status)) {
        return ['label' => $status, 'class' => 'deadline-none', 'hours_left' => null];
    }
    if (!$deadline) {
        return ['label' => 'No deadline set', 'class' => 'deadline-none', 'hours_left' => null];
    }
    $now = new DateTime();
    $due = new DateTime($deadline);
    $diffHours = ($due->getTimestamp() - $now->getTimestamp()) / 3600;

    if ($diffHours < 0) {
        return ['label' => 'Overdue', 'class' => 'deadline-red', 'hours_left' => $diffHours];
    }
    if ($diffHours <= DEADLINE_RED_HOURS) {
        return ['label' => 'Critical (<=48h)', 'class' => 'deadline-red', 'hours_left' => $diffHours];
    }
    if ($diffHours <= DEADLINE_YELLOW_HOURS) {
        return ['label' => 'Approaching (<=72h)', 'class' => 'deadline-yellow', 'hours_left' => $diffHours];
    }
    return ['label' => 'Normal', 'class' => 'deadline-normal', 'hours_left' => $diffHours];
}

/* ---------------------------------------------------------------
 * Working hours calculation (section 6)
 * Office schedule: Mon-Fri 09:00-17:30, Sat 09:00-13:30, Sun closed.
 * Returns total working minutes consumed between $start and $end.
 * ------------------------------------------------------------- */
function calculate_working_minutes(string $start, string $end): int {
    $start = new DateTime($start);
    $end   = new DateTime($end);
    if ($end <= $start) return 0;

    $totalMinutes = 0;
    $cursor = clone $start;
    $cursor->setTime(0, 0, 0);
    $lastDay = clone $end;
    $lastDay->setTime(0, 0, 0);

    while ($cursor <= $lastDay) {
        $dow = (int)$cursor->format('N'); // 1=Mon ... 7=Sun
        if ($dow >= 1 && $dow <= 6) { // Mon-Sat
            if ($dow <= 5) {
                [$openH, $openM] = explode(':', WORK_START_MON_FRI);
                [$closeH, $closeM] = explode(':', WORK_END_MON_FRI);
            } else { // Saturday
                [$openH, $openM] = explode(':', WORK_START_SAT);
                [$closeH, $closeM] = explode(':', WORK_END_SAT);
            }
            $dayOpen = (clone $cursor)->setTime((int)$openH, (int)$openM);
            $dayClose = (clone $cursor)->setTime((int)$closeH, (int)$closeM);

            $segStart = max($dayOpen, $start);
            $segEnd   = min($dayClose, $end);

            if ($segEnd > $segStart) {
                $totalMinutes += ($segEnd->getTimestamp() - $segStart->getTimestamp()) / 60;
            }
        }
        $cursor->modify('+1 day');
    }
    return (int)round($totalMinutes);
}

function format_minutes_as_hours(?int $minutes): string {
    if ($minutes === null) return 'N/A';
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    return "{$h}h {$m}m";
}

/* ---------------------------------------------------------------
 * Status change logging (audit trail)
 * ------------------------------------------------------------- */
function log_status_change(mysqli $mysqli, int $inquiryId, ?string $oldStatus, string $newStatus, int $userId): void {
    $stmt = $mysqli->prepare("INSERT INTO inquiry_status_log (inquiry_id, old_status, new_status, changed_by) VALUES (?,?,?,?)");
    $stmt->bind_param('issi', $inquiryId, $oldStatus, $newStatus, $userId);
    $stmt->execute();
}

function set_inquiry_status(mysqli $mysqli, int $inquiryId, string $newStatus, int $userId): void {
    $res = $mysqli->query("SELECT id, status FROM inquiries WHERE id = $inquiryId");
    $row = $res->fetch_assoc();
    if (!$row) return;
    $old = $row['status'];
    $stmt = $mysqli->prepare("UPDATE inquiries SET status = ? WHERE id = ?");
    $stmt->bind_param('si', $newStatus, $inquiryId);
    $stmt->execute();
    log_status_change($mysqli, $inquiryId, $old, $newStatus, $userId);
}

/* ---------------------------------------------------------------
 * Notifications (section 8) - templates are configurable in the
 * notification_templates table, editable from the backend.
 * ------------------------------------------------------------- */
function render_template(string $body, array $vars): string {
    foreach ($vars as $key => $val) {
        $body = str_replace('{' . $key . '}', (string)$val, $body);
    }
    return $body;
}

function get_template(mysqli $mysqli, string $code): ?array {
    $stmt = $mysqli->prepare("SELECT subject, body FROM notification_templates WHERE code = ?");
    $stmt->bind_param('s', $code);
    $stmt->execute();
    $res = $stmt->get_result();
    return $res->fetch_assoc() ?: null;
}

/**
 * Creates an in-app notification and sends an email via SMTP.
 */
function notify_user(mysqli $mysqli, int $userId, ?int $inquiryId, string $templateCode, array $vars): void {
    $stmt = $mysqli->prepare("SELECT name, email, role, is_active FROM users WHERE id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $recipient = $stmt->get_result()->fetch_assoc();
    if (!$recipient || (int)$recipient['is_active'] !== 1) return;
    $isAdmin = $recipient['role'] === 'admin';
    // Admins receive only the two specific events; staff receive everything.
    if ($isAdmin && !notification_allowed($templateCode)) return;

    $tpl = get_template($mysqli, $templateCode);
    if (!$tpl) return;

    $vars['user_name'] = $recipient['name'];

    // {system_ref_no} always carries the inquiry's Reference No. in every template.
    if ($inquiryId) {
        $refRow = $mysqli->query("SELECT system_ref_no, tender_reference_no FROM inquiries WHERE id = " . (int)$inquiryId)->fetch_assoc();
        if ($refRow) $vars['system_ref_no'] = inquiry_ref($refRow);
    }

    $subject = render_template($tpl['subject'], $vars);
    $message = render_template($tpl['body'], $vars);

    // In-app notification
    $stmt = $mysqli->prepare("INSERT INTO notifications (user_id, inquiry_id, type, message) VALUES (?,?,?,?)");
    $stmt->bind_param('iiss', $userId, $inquiryId, $templateCode, $message);
    $stmt->execute();
    push_to_user($mysqli, $userId, push_inquiry_title($mysqli, $inquiryId), $message,
        $inquiryId ? APP_URL . '/inquiries/view.php?id=' . $inquiryId : '');

    // Email via SMTP: staff get every event, admins only the two specific ones.
    if ($recipient['email']) {
        require_once __DIR__ . '/mailer.php';
        send_smtp_email($recipient['email'], $subject, $message);
    }
}

/**
 * In-app and email notice about an inquiry event. Staff assigned to the
 * inquiry receive every activity; admins receive only the two specific events.
 * $skip: users already told about this through another notification.
 */
function notify_inquiry_activity(mysqli $mysqli, int $inquiryId, int $actorId, string $type, string $message, array $skip = []): void {
    $ids = [];
    $st = $mysqli->prepare("SELECT assigned_to AS uid FROM inquiries WHERE id = ? AND assigned_to IS NOT NULL
                            UNION SELECT user_id FROM inquiry_assignments WHERE inquiry_id = ?");
    $st->bind_param('ii', $inquiryId, $inquiryId);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $ids[(int)$r['uid']] = true;

    // Admins get only the two specific events; staff get every activity.
    if (notification_allowed($type)) {
        $res = $mysqli->query("SELECT id FROM users WHERE is_active = 1 AND role = 'admin'");
        while ($r = $res->fetch_assoc()) $ids[(int)$r['id']] = true;
    } else {
        foreach (array_keys($ids) as $uid) {
            $ur = $mysqli->prepare("SELECT role FROM users WHERE id = ? AND is_active = 1");
            $ur->bind_param('i', $uid);
            $ur->execute();
            $urow = $ur->get_result()->fetch_assoc();
            if (!$urow || $urow['role'] === 'admin') unset($ids[$uid]);
        }
    }

    unset($ids[$actorId], $ids[0]);
    foreach ($skip as $s) unset($ids[(int)$s]);
    if (!$ids) return;

    $ins = $mysqli->prepare("INSERT INTO notifications (user_id, inquiry_id, type, message) VALUES (?, ?, ?, ?)");
    $emailStmt = $mysqli->prepare("SELECT email FROM users WHERE id = ? AND is_active = 1");
    $title = push_inquiry_title($mysqli, $inquiryId);
    $link = APP_URL . '/inquiries/view.php?id=' . $inquiryId;
    foreach (array_keys($ids) as $uid) {
        $ins->bind_param('iiss', $uid, $inquiryId, $type, $message);
        $ins->execute();
        if ($ins->affected_rows > 0) push_to_user($mysqli, $uid, $title, $message, $link);

        $emailStmt->bind_param('i', $uid);
        $emailStmt->execute();
        $email = (string)($emailStmt->get_result()->fetch_assoc()['email'] ?? '');
        if ($email !== '') {
            require_once __DIR__ . '/mailer.php';
            send_smtp_email($email, 'IMS - ' . $title, $message . "\n\n" . $link);
        }
    }
}

function unread_notification_count(mysqli $mysqli, int $userId): int {
    $stmt = $mysqli->prepare("SELECT COUNT(*) c FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    return (int)$stmt->get_result()->fetch_assoc()['c'];
}

function flash_set(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function flash_get(): ?array {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}

function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * A record wasn't found (bad/old id in the URL, or the row was deleted).
 * Ends the page here, but properly - a bare die('...') after header.php has
 * already printed the topbar leaves the page half-open (no closing tags, no
 * footer) with just a line of unstyled text sitting in an otherwise-empty
 * content area, which reads as a blank page rather than an error message.
 */
function not_found(string $what): never {
    http_response_code(404);
    echo '<div class="card"><p class="empty-state">' . h($what) . ' not found. It may have been removed, or the link is out of date.</p>'
        . '<a href="javascript:history.back()" class="btn btn-outline btn-sm">Go Back</a></div>';
    require_once __DIR__ . '/footer.php';
    exit;
}

/**
 * Permanently deletes a customer record. Linked inquiries, customer
 * quotations and orders are kept for history; their customer_id is cleared
 * first so the foreign keys never block the delete. The whole operation is
 * wrapped in a transaction.
 */
function delete_customer(mysqli $mysqli, int $customerId): bool {
    $mysqli->begin_transaction();
    try {
        foreach (['inquiries', 'customer_quotations', 'orders'] as $table) {
            $stmt = $mysqli->prepare("UPDATE $table SET customer_id = NULL WHERE customer_id = ?");
            $stmt->bind_param('i', $customerId);
            $stmt->execute();
        }

        $stmt = $mysqli->prepare("DELETE FROM customers WHERE id = ?");
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $deleted = $stmt->affected_rows > 0;

        $mysqli->commit();
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }

    return $deleted;
}

/**
 * Permanently deletes an inquiry and everything that belongs to it:
 * items, notes, status history, notifications, RFQs/supplier quotes,
 * customer quotations, costing, tenders and orders. Children are removed
 * before parents so foreign keys never block the delete, and the whole
 * operation is wrapped in a transaction.
 *
 * Returns the uploaded-file paths recorded against the inquiry so the caller
 * can remove them from disk after the database commit.
 */
function delete_inquiry(mysqli $mysqli, int $inquiryId): array {
    $files = [];
    $addPath = function (?string $path) use (&$files): void {
        if ($path !== null && $path !== '') $files[] = $path;
    };

    $stmt = $mysqli->prepare("SELECT attachment_path, courier_slip_path FROM inquiries WHERE id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $inquiry = $stmt->get_result()->fetch_assoc();
    if (!$inquiry) return [];

    $addPath($inquiry['attachment_path']);
    $addPath($inquiry['courier_slip_path']);

    $stmt = $mysqli->prepare("SELECT attachment_path FROM supplier_quotations WHERE inquiry_id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) $addPath($row['attachment_path']);

    $stmt = $mysqli->prepare("SELECT courier_slip_path, attachment_path FROM customer_quotations WHERE inquiry_id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) {
        $addPath($row['courier_slip_path']);
        $addPath($row['attachment_path']);
    }

    $stmt = $mysqli->prepare("SELECT attachment_path FROM inquiry_notes WHERE inquiry_id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) $addPath($row['attachment_path']);

    $extraWhere = "(entity_type IN ('attachment','slip') AND entity_id = $inquiryId)
        OR (entity_type IN ('supplier_quote','supplier_quote_admin') AND entity_id IN (SELECT id FROM supplier_quotations WHERE inquiry_id = $inquiryId))
        OR (entity_type = 'quotation' AND entity_id IN (SELECT id FROM customer_quotations WHERE inquiry_id = $inquiryId))
        OR (entity_type = 'message' AND entity_id IN (SELECT id FROM inquiry_notes WHERE inquiry_id = $inquiryId))";
    $rows = $mysqli->query("SELECT file_path FROM file_attachments WHERE $extraWhere");
    while ($row = $rows->fetch_assoc()) $addPath($row['file_path']);

    $mysqli->begin_transaction();
    try {
        $mysqli->query("DELETE FROM file_attachments WHERE $extraWhere");
        $delete = function (string $sql) use ($mysqli, $inquiryId): void {
            $stmt = $mysqli->prepare($sql);
            $stmt->bind_param('i', $inquiryId);
            $stmt->execute();
        };

        $delete("DELETE oi FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.inquiry_id = ?");
        $delete("DELETE FROM orders WHERE inquiry_id = ?");
        $delete("DELETE qi FROM quotation_items qi JOIN customer_quotations q ON q.id = qi.quotation_id WHERE q.inquiry_id = ?");
        $delete("DELETE FROM customer_quotations WHERE inquiry_id = ?");
        $delete("DELETE FROM supplier_quotations WHERE inquiry_id = ?");
        $delete("DELETE FROM rfq_items WHERE rfq_id IN (SELECT id FROM rfqs WHERE inquiry_id = ?)");
        $delete("DELETE FROM rfqs WHERE inquiry_id = ?");
        $delete("DELETE FROM costings WHERE inquiry_id = ?");
        $delete("DELETE FROM tenders WHERE inquiry_id = ?");
        $delete("DELETE FROM inquiry_notes WHERE inquiry_id = ?");
        $delete("DELETE FROM inquiry_status_log WHERE inquiry_id = ?");
        $delete("DELETE FROM notifications WHERE inquiry_id = ?");
        $delete("DELETE FROM inquiry_items WHERE inquiry_id = ?");
        $delete("DELETE FROM inquiries WHERE id = ?");

        $mysqli->commit();
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }

    return $files;
}

/**
 * Removes files returned by delete_inquiry() from /uploads. Paths are
 * re-checked so only files inside the uploads directory can be unlinked.
 */
function delete_inquiry_files(array $paths): void {
    $root     = dirname(__DIR__);
    $uploads  = realpath($root . '/uploads');
    if ($uploads === false) return;

    foreach (array_unique($paths) as $path) {
        $target = $root . '/' . ltrim((string)$path, '/');
        $real   = realpath($target);
        if ($real !== false && str_starts_with($real, $uploads . DIRECTORY_SEPARATOR) && is_file($real)) {
            @unlink($real);
        }
    }
}

/**
 * Workflow gate helper. Returns the actions the current user may perform
 * on an inquiry given its current status. Used by inquiries/view.php.
 */
function inquiry_actions(array $inquiryRow, ?int $userId): array {
    $isAdmin = can('inquiry_view_all');
    $isAssigned = isset($inquiryRow['assigned_to']) && (int)$inquiryRow['assigned_to'] === $userId;
    $canProcess = $isAdmin || $isAssigned;
    $open = is_open_status($inquiryRow['status'] ?? '');

    $actions = [];
    if (can('inquiry_staff_actions') && $canProcess) {
        if (($inquiryRow['status'] ?? '') === 'Assigned') {
            $actions['start_processing'] = ['label' => 'Start Processing', 'class' => 'btn-success'];
        }
        if (in_array($inquiryRow['status'] ?? '', ['Assigned', 'Staff Processing'], true)) {
            $actions['complete_work'] = ['label' => 'Mark Work Completed', 'class' => 'btn-primary'];
        }
        if (($inquiryRow['status'] ?? '') === 'Price Awaiting') {
            $actions['edit_authorized_price'] = ['label' => 'Set Authorized Price', 'class' => 'btn-primary', 'admin_only' => true];
        }
        if (($inquiryRow['status'] ?? '') === 'Priced') {
            $actions['submit_offer'] = ['label' => 'Submit Offer', 'class' => 'btn-primary'];
        }
        if (($inquiryRow['status'] ?? '') === 'Offer Submitted') {
            $actions['save_tracking'] = ['label' => 'Save Courier Tracking', 'class' => 'btn-secondary'];
            $actions['complete'] = ['label' => 'Mark Completed', 'class' => 'btn-success'];
        }
    }
    if (can('inquiry_pricing') && ($inquiryRow['status'] ?? '') === 'Price Awaiting') {
        $actions['authorize_pricing'] = ['label' => 'Authorize Pricing', 'class' => 'btn-success', 'admin_only' => true];
    }
    if (can('inquiry_cancel') && $open) {
        $actions['cancel'] = ['label' => 'Cancel Inquiry', 'class' => 'btn-danger'];
    }
    if (can('inquiry_reopen') && is_terminal_status($inquiryRow['status'] ?? '')) {
        $actions['reopen'] = ['label' => 'Reopen Inquiry', 'class' => 'btn-secondary', 'admin_only' => true];
    }
    if (can('inquiry_clarify') && $open) {
        $actions['set_clarification'] = ['label' => 'Set Pending Clarification', 'class' => 'btn-secondary', 'admin_only' => true];
        $actions['resume_processing'] = ['label' => 'Resume Processing', 'class' => 'btn-secondary', 'admin_only' => true];
    }
    return $actions;
}

/**
 * Validates and stores an upload in /uploads/<dir>.
 * Returns ['ok'=>bool, 'path'=>?RH, 'error'=>?string].
 * Path is stored relative to the document root (e.g. uploads/attachments/...).
 */
function upload_file(array $file, string $dir, array $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'msg'], int $maxBytes = MAX_ATTACHMENT_BYTES): array {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null, 'error' => null];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'path' => null, 'error' => 'Upload failed (error code ' . $file['error'] . ').'];
    }
    if ($file['size'] > $maxBytes) {
        return ['ok' => false, 'path' => null, 'error' => 'File is too large (max ' . round($maxBytes / 1048576) . ' MB).'];
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        return ['ok' => false, 'path' => null, 'error' => 'File type "' . $ext . '" is not allowed.'];
    }

    $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
    if ($finfo) {
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if ($mime && in_array($mime, ['text/plain', 'application/octet-stream'], true) && file_exists($file['tmp_name']) && is_file($file['tmp_name']) && filesize($file['tmp_name']) === 0) {
            // keep going; empty check handled by size above
        }
    }

    $dir = preg_replace('/[^a-zA-Z0-9_-]/', '', $dir) ?: 'attachments';
    $root = dirname(__DIR__);
    $targetDir = $root . '/uploads/' . $dir;
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0775, true);
    }
    if (!is_dir($targetDir) || !is_writable($targetDir)) {
        return ['ok' => false, 'path' => null, 'error' => 'Upload directory is not writable.'];
    }

    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    $target = $targetDir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        return ['ok' => false, 'path' => null, 'error' => 'Could not save the uploaded file.'];
    }
    @chmod($target, 0644);
    return ['ok' => true, 'path' => 'uploads/' . $dir . '/' . $name, 'error' => null];
}

/** The number shown for an inquiry: its Reference No., or the internal number on older records without one. */
function inquiry_ref(array $inquiry): string {
    $ref = trim((string)($inquiry['tender_reference_no'] ?? ''));
    return $ref !== '' ? $ref : (string)($inquiry['system_ref_no'] ?? '');
}

const MAX_ATTACHMENTS = 5;

/** The table and path column holding the first file of each attachment kind. */
function attachment_column(string $kind): array {
    $map = [
        'attachment'           => ['inquiries', 'attachment_path'],
        'slip'                 => ['inquiries', 'courier_slip_path'],
        'supplier_quote'       => ['supplier_quotations', 'attachment_path'],
        'supplier_quote_admin' => ['supplier_quotations', 'admin_attachment_path'],
        'quotation'            => ['customer_quotations', 'attachment_path'],
        'message'              => ['inquiry_notes', 'attachment_path'],
    ];
    return $map[$kind];
}

/** Every file of one record, first file first. */
function attachment_files(mysqli $mysqli, string $kind, int $entityId): array {
    [$table, $col] = attachment_column($kind);
    if (in_array($kind, ['attachment', 'slip'], true)) {
        $idParam = 'inquiry_id';
    } elseif ($kind === 'message') {
        $idParam = 'message_id';
    } else {
        $idParam = 'quote_id';
    }
    $paths = [];
    $row = $mysqli->query("SELECT $col AS p FROM $table WHERE id = " . $entityId)->fetch_assoc();
    if (!empty($row['p'])) $paths[] = ['path' => $row['p'], 'name' => basename($row['p'])];
    $st = $mysqli->prepare("SELECT file_path, original_name FROM file_attachments WHERE entity_type = ? AND entity_id = ? ORDER BY id");
    $st->bind_param('si', $kind, $entityId);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $paths[] = ['path' => $r['file_path'], 'name' => $r['original_name'] ?: basename($r['file_path'])];
    }
    $out = [];
    foreach ($paths as $i => $p) {
        $value = basename($p['path']);
        $out[] = [
            'name'  => $p['name'],
            'value' => $value,
            'url'   => APP_URL . '/download.php?kind=' . $kind . '&' . $idParam . '=' . $entityId . '&file=' . urlencode($value),
        ];
    }
    return $out;
}

/** The files posted under one input; $idx picks a row of a name[idx][] input. */
function posted_files(string $field, $idx = null): array {
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'])) return [];
    $slice = function (string $k) use ($f, $idx) {
        return $idx === null ? ($f[$k] ?? []) : ($f[$k][$idx] ?? []);
    };
    $names = $slice('name');
    if (!is_array($names)) return [];
    $out = [];
    foreach ($names as $i => $name) {
        $error = (int)($slice('error')[$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE || $name === '') continue;
        $out[] = [
            'name'     => (string)$name,
            'type'     => (string)($slice('type')[$i] ?? ''),
            'tmp_name' => (string)($slice('tmp_name')[$i] ?? ''),
            'error'    => $error,
            'size'     => (int)($slice('size')[$i] ?? 0),
        ];
    }
    return $out;
}

/** The saved files the user crossed out on the form. */
function posted_removals(): array {
    return array_values(array_filter(array_map(
        fn($v) => basename((string)$v),
        (array)($_POST['remove_attachments'] ?? [])
    )));
}

/**
 * Saves posted files to disk, all or nothing. $alreadyKept is how many saved
 * files the record keeps, so the limit covers saved and new files together.
 * Returns ['files' => [[path, name]], 'errors' => []].
 */
function attachments_upload(array $posted, string $dir, array $allowedExt, int $maxBytes = MAX_ATTACHMENT_BYTES, int $alreadyKept = 0): array {
    if ($alreadyKept + count($posted) > MAX_ATTACHMENTS) {
        return ['files' => [], 'errors' => ['You can attach up to ' . MAX_ATTACHMENTS . ' files.']];
    }
    $saved = [];
    $errors = [];
    foreach ($posted as $file) {
        $upload = upload_file($file, $dir, $allowedExt, $maxBytes);
        if (!$upload['ok']) {
            $errors[] = $file['name'] . ': ' . $upload['error'];
        } elseif ($upload['path']) {
            $saved[] = ['path' => $upload['path'], 'name' => $file['name']];
        }
    }
    if ($errors) {
        delete_inquiry_files(array_column($saved, 'path'));
        return ['files' => [], 'errors' => $errors];
    }
    return ['files' => $saved, 'errors' => []];
}

/** How many saved files remain once the posted removals are applied. */
function attachments_kept_count(mysqli $mysqli, string $kind, int $entityId, array $removals): int {
    $n = 0;
    foreach (attachment_files($mysqli, $kind, $entityId) as $f) {
        if (!in_array($f['value'], $removals, true)) $n++;
    }
    return $n;
}

/** Attaches uploaded files to a record; the first goes in the path column if it is free. */
function attachments_link(mysqli $mysqli, string $kind, int $entityId, array $uploaded, ?int $userId): void {
    [$table, $col] = attachment_column($kind);
    foreach ($uploaded as $file) {
        $row = $mysqli->query("SELECT $col AS p FROM $table WHERE id = " . $entityId)->fetch_assoc();
        if (($row['p'] ?? null) === $file['path']) continue;
        if (empty($row['p'])) {
            $up = $mysqli->prepare("UPDATE $table SET $col = ? WHERE id = ?");
            $up->bind_param('si', $file['path'], $entityId);
            $up->execute();
            continue;
        }
        $ins = $mysqli->prepare("INSERT INTO file_attachments (entity_type, entity_id, file_path, original_name, uploaded_by) VALUES (?,?,?,?,?)");
        $ins->bind_param('sissi', $kind, $entityId, $file['path'], $file['name'], $userId);
        $ins->execute();
    }
}

/** Deletes crossed-out files of a record; the next file takes over the path column. */
function attachments_remove(mysqli $mysqli, string $kind, int $entityId, array $removals): void {
    if (!$removals) return;
    [$table, $col] = attachment_column($kind);
    $st = $mysqli->prepare("SELECT id, file_path FROM file_attachments WHERE entity_type = ? AND entity_id = ? ORDER BY id");
    $st->bind_param('si', $kind, $entityId);
    $st->execute();
    $extras = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $gone = [];
    foreach ($extras as $k => $ex) {
        if (in_array(basename($ex['file_path']), $removals, true)) {
            $mysqli->query("DELETE FROM file_attachments WHERE id = " . (int)$ex['id']);
            $gone[] = $ex['file_path'];
            unset($extras[$k]);
        }
    }
    $row = $mysqli->query("SELECT $col AS p FROM $table WHERE id = " . $entityId)->fetch_assoc();
    if (!empty($row['p']) && in_array(basename($row['p']), $removals, true)) {
        $gone[] = $row['p'];
        $next = array_shift($extras);
        $nextPath = $next['file_path'] ?? null;
        $up = $mysqli->prepare("UPDATE $table SET $col = ? WHERE id = ?");
        $up->bind_param('si', $nextPath, $entityId);
        $up->execute();
        if ($next) $mysqli->query("DELETE FROM file_attachments WHERE id = " . (int)$next['id']);
    }
    delete_inquiry_files($gone);
}

/** Drops the extra files of a record that is being deleted or reset. */
function attachments_forget(mysqli $mysqli, string $kind, int $entityId): void {
    $st = $mysqli->prepare("SELECT file_path FROM file_attachments WHERE entity_type = ? AND entity_id = ?");
    $st->bind_param('si', $kind, $entityId);
    $st->execute();
    $paths = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'file_path');
    $del = $mysqli->prepare("DELETE FROM file_attachments WHERE entity_type = ? AND entity_id = ?");
    $del->bind_param('si', $kind, $entityId);
    $del->execute();
    delete_inquiry_files($paths);
}

/** The picker markup; assets/multi-file.js adds the previews and crosses. */
function attachment_picker(string $name, string $accept, array $existing = [], bool $required = false, string $id = ''): string {
    return '<div class="mf" data-mf data-max="' . MAX_ATTACHMENTS . '" data-existing="' . h(json_encode($existing, JSON_UNESCAPED_UNICODE)) . '">'
        . '<input type="file" class="mf-input" name="' . h($name) . '[]" multiple accept="' . h($accept) . '"'
        . ($id !== '' ? ' id="' . h($id) . '"' : '') . ($required ? ' required' : '') . '>'
        . '<div class="mf-hint">or drag &amp; drop files here</div>'
        . '<div class="mf-msg" hidden></div><div class="mf-list"></div></div>';
}

/**
 * Returns a human readable remaining time compared to the closing date
 * (based on actual working hours).
 */
function remaining_time(?string $deadline, ?string $status = null): array {
    if ($status !== null && is_terminal_status($status)) {
        return ['label' => $status, 'class' => 'deadline-none'];
    }
    if (!$deadline) {
        return ['label' => 'No deadline', 'class' => 'deadline-none'];
    }
    $minutes = calculate_working_minutes(date('Y-m-d H:i:s'), $deadline);
    $now = new DateTime();
    $due = new DateTime($deadline);
    $rawHours = ($due->getTimestamp() - $now->getTimestamp()) / 3600;

    if ($rawHours <= 0) {
        return ['label' => 'Overdue by ' . format_minutes_as_hours(abs($minutes)), 'class' => 'deadline-red'];
    }
    if ($rawHours <= DEADLINE_RED_HOURS) {
        return ['label' => 'Critical - ' . format_minutes_as_hours($minutes) . ' left', 'class' => 'deadline-red'];
    }
    if ($rawHours <= DEADLINE_YELLOW_HOURS) {
        return ['label' => 'Urgent - ' . format_minutes_as_hours($minutes) . ' left', 'class' => 'deadline-yellow'];
    }
    return ['label' => format_minutes_as_hours($minutes) . ' remaining', 'class' => 'deadline-normal'];
}

/**
 * Row-level check: admin vs. the authorising user for a given inquiry/target.
 * Supports multi-assignment via inquiry_assignments.
 */
function user_can_access_inquiry(mysqli $mysqli, int $userId, ?int $inquiryId): bool {
    if (!$inquiryId) return false;
    $stmt = $mysqli->prepare("SELECT assigned_to, created_by FROM inquiries WHERE id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) return false;
    $me = current_user();
    if (can('inquiry_view_all')) return true;
    if ((int)$row['assigned_to'] === $userId) return true;
    $a = $mysqli->prepare("SELECT 1 FROM inquiry_assignments WHERE inquiry_id = ? AND user_id = ? LIMIT 1");
    $a->bind_param('ii', $inquiryId, $userId);
    $a->execute();
    return $a->get_result()->num_rows > 0;
}

/** Status-filter value on the inquiry list for pending cancellation requests. */
const CANCEL_REQUEST_FILTER = 'Cancellation Requested';
// Stored status that an admin sets by hand from the inquiry page
// (the system no longer flags it automatically).
const NOT_COMPLETED_FILTER = 'Not Completed by user';

/** A stored quantity for a number input: 5.000 -> 5, 2.500 -> 2.5. */
function qty_input_value($qty): string {
    $qty = trim((string)$qty);
    if ($qty === '' || !is_numeric($qty)) return $qty;
    return rtrim(rtrim(number_format((float)$qty, 3, '.', ''), '0'), '.');
}

/** Units offered on supplier quotation forms. */
function supplier_unit_options(): array {
    return ['kg', 'g', 'ton', 'litre', 'ml', 'meter', 'ft', 'piece', 'set', 'box', 'bag', 'drum', 'roll', 'pair', 'dozen', 'pack', 'carton', 'bundle', 'sheet', 'length', 'unit', 'lot', 'liter', 'pcs'];
}

/** True when the page is shown inside a popup (iframe) on another page. */
function is_embed(): bool {
    return !empty($_GET['embed']) || !empty($_POST['embed']);
}

/**
 * Redirect after a save. Inside a popup the whole parent page is sent to
 * $url (and reloaded when it is the same page), so the popup closes.
 */
function embed_redirect(string $url): void {
    if (is_embed()) {
        echo '<script>(function (u) { var t = window.top, n = new URL(u, t.location.href);'
           . ' if (n.pathname + n.search === t.location.pathname + t.location.search) { t.location.hash = n.hash; t.location.reload(); }'
           . ' else { t.location.href = n.href; } })(' . json_encode($url) . ');</script>';
        exit;
    }
    header('Location: ' . $url);
    exit;
}


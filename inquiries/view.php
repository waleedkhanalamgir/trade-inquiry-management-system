<?php
$pageTitle = 'Inquiry Detail';
require_once __DIR__ . '/../includes/header.php';

$me = current_user();
$id = (int)($_GET['id'] ?? 0);

$stmt = $mysqli->prepare("SELECT i.*, u.name AS assigned_name, u.email AS assigned_email, u.designation AS assigned_designation,
                                 c.name AS created_name,
                                 cu.name AS customer_name, cu.contact_person AS master_contact_person,
                                 cu.email AS master_email, cu.phone AS master_phone,
                                 pb.name AS priced_by_name,
                                 cb.name AS completed_by_name,
                                 prq.name AS price_requested_name
                           FROM inquiries i
                           LEFT JOIN users u ON u.id = i.assigned_to
                           LEFT JOIN users c ON c.id = i.created_by
                           LEFT JOIN customers cu ON cu.id = i.customer_id
                           LEFT JOIN users pb ON pb.id = i.price_authorized_by
                           LEFT JOIN users cb ON cb.id = i.completed_by
                           LEFT JOIN users prq ON prq.id = i.price_requested_by
                           WHERE i.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$inquiry = $stmt->get_result()->fetch_assoc();
if (!$inquiry) { not_found('Inquiry'); }

if (!can('inquiry_view_all') && (int)$inquiry['assigned_to'] !== (int)$me['id'] && !user_can_access_inquiry($mysqli, (int)$me['id'], $id)) {
    http_response_code(403);
    die('You do not have access to this inquiry.');
}

$canEdit       = can('inquiry_edit');
$canManageItems = can('inquiry_items_manage');
$canAddItems    = can('inquiry_items_add') && ($isAdmin = can('inquiry_view_all') ? true : ((int)$inquiry['assigned_to'] === (int)$me['id'] || user_can_access_inquiry($mysqli, (int)$me['id'], $id)));
$canSubAssign  = can('inquiry_sub_assign');       // only an admin may hand an inquiry to another user
$canStaff      = can('inquiry_staff_actions');
$canPricing    = can('inquiry_pricing');
$canCancel     = can('inquiry_cancel');
$canRequestCancel = can('inquiry_cancel_request');
$cancelRequested  = trim((string)($inquiry['cancel_request_reason'] ?? '')) !== '';
$canDelete     = can('inquiry_delete');
$canReopen     = can('inquiry_reopen');
$canClarify    = can('inquiry_clarify');
$canSeeBuyer   = can('inquiry_buyer_details');    // buyer contact name / email / phone
$canSeeCustomer = can('customer_identity');       // customer / client name
$canSeeReceived = can('inquiry_receiving_date');  // the original inquiry receiving date
$status        = $inquiry['status'];
$isAssigned    = (int)$inquiry['assigned_to'] === (int)$me['id'] || user_can_access_inquiry($mysqli, (int)$me['id'], $id);
// Get all assignees for display
$allAssignees = [];
$aas = $mysqli->prepare("SELECT u.id, u.name FROM inquiry_assignments ia JOIN users u ON u.id = ia.user_id WHERE ia.inquiry_id = ? ORDER BY u.name");
$aas->bind_param('i', $id);
$aas->execute();
$ar = $aas->get_result();
while ($a = $ar->fetch_assoc()) {
    $allAssignees[] = $a;
}
if (empty($allAssignees) && !empty($inquiry['assigned_to']) && !empty($inquiry['assigned_name'])) {
    $allAssignees[] = ['id' => (int)$inquiry['assigned_to'], 'name' => $inquiry['assigned_name']];
}
$isStaffOrAdmin = can('inquiry_view_all') || $isAssigned;
$isOpen        = is_open_status($status);
$canAddItems    = can('inquiry_items_add') && ($isStaffOrAdmin);
$remaining     = remaining_time($inquiry['closing_date'], $inquiry['status']);

// History
$hist = $mysqli->prepare("SELECT l.*, u.name FROM inquiry_status_log l JOIN users u ON u.id = l.changed_by WHERE inquiry_id = ? ORDER BY changed_at ASC");
$hist->bind_param('i', $id);
$hist->execute();
$history = $hist->get_result();

// Items
$itemsStmt = $mysqli->prepare("SELECT ii.*, it.category AS master_category FROM inquiry_items ii LEFT JOIN items it ON it.id = ii.item_id WHERE ii.inquiry_id = ? ORDER BY ii.id");
$itemsStmt->bind_param('i', $id);
$itemsStmt->execute();
$inquiryItems = $itemsStmt->get_result();

/* ---------------------------------------------------------------
 * POST action handlers
 * ------------------------------------------------------------- */
/**
 * Pricing is authorised per product: as soon as any product on an open inquiry
 * has an admin price (set via "Use" on the supplier quote
 * table), the inquiry moves to "Priced" on its own. The authorised total is
 * the sum of price x quantity when all products share one currency.
 */
function inquiry_auto_price(mysqli $mysqli, int $inquiryId, array $by): bool {
    $inq = $mysqli->query("SELECT status, system_ref_no, assigned_to, currency FROM inquiries WHERE id = " . $inquiryId)->fetch_assoc();
    $from = $inq['status'] ?? '';
    if (in_array($from, ['', 'Completed', 'Cancelled'], true)) return false;
    $prePriced = in_array($from, ['Assigned', 'Staff Processing', 'Price Awaiting'], true);

    $st = $mysqli->prepare("SELECT quantity, admin_price, admin_price_currency FROM inquiry_items WHERE inquiry_id = ?");
    $st->bind_param('i', $inquiryId);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$items) return false;

    // One authorised price is enough to move on to the offer; products
    // without a price are left out of the total.
    $total = 0.0;
    $currencies = [];
    foreach ($items as $it) {
        if ($it['admin_price'] === null) continue;
        $total += (float)$it['quantity'] * (float)$it['admin_price'];
        $currencies[$it['admin_price_currency'] ?: ($inq['currency'] ?: 'USD')] = true;
    }
    if (!$currencies) {
        // Every admin price was cleared after pricing: drop the old total.
        if (!$prePriced) {
            $clr = $mysqli->prepare("UPDATE inquiries SET authorized_price = NULL WHERE id = ?");
            $clr->bind_param('i', $inquiryId);
            $clr->execute();
        }
        return false;
    }
    $cur = count($currencies) === 1 ? array_key_first($currencies) : ($inq['currency'] ?: 'USD');
    $authTotal = count($currencies) === 1 ? $total : null;

    $now = date('Y-m-d H:i:s');
    if (!$prePriced) {
        // Already past pricing: a revised admin price only updates the total.
        $rev = $mysqli->prepare("UPDATE inquiries SET authorized_price=?, currency=?, price_authorized_at=?, price_authorized_by=? WHERE id=?");
        $rev->bind_param('dssii', $authTotal, $cur, $now, $by['id'], $inquiryId);
        $rev->execute();
        return false;
    }
    $up = $mysqli->prepare("UPDATE inquiries SET authorized_price=?, currency=?, price_authorized_at=?, price_authorized_by=?, status='Priced' WHERE id=? AND status IN ('Assigned','Staff Processing','Price Awaiting')");
    $up->bind_param('dssii', $authTotal, $cur, $now, $by['id'], $inquiryId);
    $up->execute();
    if ($up->affected_rows < 1) return false;

    log_status_change($mysqli, $inquiryId, $from, 'Priced', (int)$by['id']);
    if ((int)($inq['assigned_to'] ?? 0) > 0) {
        notify_user($mysqli, (int)$inq['assigned_to'], $inquiryId, 'pricing_authorized', [
            'system_ref_no'        => $inq['system_ref_no'],
            'authorized_price'     => $authTotal !== null ? money($authTotal) : 'per product',
            'currency'             => $cur,
            'unit'                 => '-',
            'pricing_instructions' => '-',
        ]);
    }
    return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    // ── Delete inquiry (admin only) ─────────────────────────────
    if (isset($_POST['delete_inquiry']) && $canDelete) {
        $files = delete_inquiry($mysqli, $id);
        delete_inquiry_files($files);
        flash_set('Inquiry ' . inquiry_ref($inquiry) . ' and all related records were deleted.');
        header('Location: ' . APP_URL . '/inquiries/list.php');
        exit;
    }

    // ── Notes & follow-ups ──────────────────────────────────────
    if (isset($_POST['add_note'])) {
        $noteText  = trim($_POST['note_text'] ?? '');
        $followUp  = trim($_POST['follow_up_date'] ?? '');
        if ($noteText !== '') {
            $noteUrl = APP_URL . '/inquiries/view.php?id=' . $id . '#notes';
            try {
                $uploaded = attachments_upload(posted_files('message_attachment'), 'attachments', INQUIRY_ATTACHMENT_EXTS);
            } catch (Throwable $e) {
                error_log('Message attachment upload: ' . $e->getMessage());
                $uploaded = ['files' => [], 'errors' => ['Could not read the uploaded file.']];
            }
            if ($uploaded['errors']) {
                flash_set('Attachment upload failed: ' . implode(' ', $uploaded['errors']), 'error');
                header('Location: ' . $noteUrl);
                exit;
            }
            $noteStmt = $mysqli->prepare("INSERT INTO inquiry_notes (inquiry_id, user_id, note, follow_up_date) VALUES (?,?,?,?)");
            $followUpDb = $followUp !== '' ? $followUp : null;
            $noteStmt->bind_param('iiss', $id, $me['id'], $noteText, $followUpDb);
            $noteStmt->execute();
            $noteId = (int)$noteStmt->insert_id;
            $attachError = '';
            if ($uploaded['files']) {
                try {
                    attachments_link($mysqli, 'message', $noteId, $uploaded['files'], (int)$me['id']);
                } catch (Throwable $e) {
                    error_log('Message attachment link: ' . $e->getMessage());
                    $attachError = ' The file could not be saved; the message was posted without it.';
                }
            }
            $activity = ($me['name'] ?? 'Someone') . ' wrote: ' . (mb_strlen($noteText) > 150 ? mb_substr($noteText, 0, 150) . '...' : $noteText);
            if ($uploaded['files'] && !$attachError) $activity .= ' (' . count($uploaded['files']) . ' attachment' . (count($uploaded['files']) > 1 ? 's' : '') . ')';
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'message', $activity);
            flash_set('Note added.' . $attachError, $attachError ? 'error' : 'success');
            header('Location: ' . $noteUrl);
            exit;
        }
    }

    if (isset($_POST['request_clarification']) && $canClarify && $isOpen) {
        $clarification = trim($_POST['clarification_text'] ?? '');
        if ($clarification !== '') {
            $noteStmt = $mysqli->prepare("INSERT INTO inquiry_notes (inquiry_id, user_id, note) VALUES (?,?,?)");
            $fullNote = "[CLARIFICATION REQUESTED] " . $clarification;
            $noteStmt->bind_param('iis', $id, $me['id'], $fullNote);
            $noteStmt->execute();
            if ((int)($inquiry['assigned_to'] ?? 0) > 0) {
                notify_user($mysqli, (int)$inquiry['assigned_to'], $id, 'clarification', [
                    'user_name' => $inquiry['assigned_name'] ?? 'Staff',
                    'system_ref_no' => $inquiry['system_ref_no'],
                    'clarification' => $clarification,
                ]);
            }
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'clarification',
                ($me['name'] ?? 'Someone') . ' asked for clarification: ' . $clarification, [(int)($inquiry['assigned_to'] ?? 0)]);
            flash_set('Clarification request sent.');
            header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#notes');
            exit;
        }
    }

    if (isset($_POST['add_item']) && ($canManageItems || $canAddItems) && $isOpen) {
        $name = trim($_POST['item_name'] ?? '');
        if ($name !== '') {
            $spec   = trim($_POST['item_spec'] ?? '');
            $qty    = (float)($_POST['item_qty'] ?? 1);
            $unit   = trim($_POST['item_unit'] ?? '');
            $make   = trim($_POST['item_make'] ?? '');
            $origin = trim($_POST['item_origin'] ?? '');
            $itemStmt = $mysqli->prepare("INSERT INTO inquiry_items (inquiry_id, item_name, specification, quantity, unit, required_make, required_origin) VALUES (?,?,?,?,?,?,?)");
            $itemStmt->bind_param('issdsss', $id, $name, $spec, $qty, $unit, $make, $origin);
            $itemStmt->execute();
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'item', ($me['name'] ?? 'Someone') . ' added item "' . $name . '".');
            flash_set('Item added to inquiry.');
            header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#items');
            exit;
        }
    }

    if (isset($_POST['edit_item']) && ($canManageItems || $canAddItems) && $isOpen) {
        $itemError = update_inquiry_item($mysqli, $id, (int)$_POST['edit_item'], [
            'item_name'       => $_POST['item_name'] ?? '',
            'specification'   => $_POST['item_spec'] ?? '',
            'quantity'        => $_POST['item_qty'] ?? '',
            'unit'            => $_POST['item_unit'] ?? '',
            'required_make'   => $_POST['item_make'] ?? '',
            'required_origin' => $_POST['item_origin'] ?? '',
        ]);
        if (!$itemError) {
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'item',
                ($me['name'] ?? 'Someone') . ' updated item "' . trim((string)($_POST['item_name'] ?? '')) . '".');
        }
        flash_set($itemError ?? 'Item updated.', $itemError ? 'error' : 'success');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#items');
        exit;
    }

    if (isset($_POST['delete_item']) && ($canManageItems || ($canAddItems && $isOpen))) {
        $itemId = (int)$_POST['delete_item'];
        $nameStmt = $mysqli->prepare("SELECT item_name FROM inquiry_items WHERE id = ? AND inquiry_id = ?");
        $nameStmt->bind_param('ii', $itemId, $id);
        $nameStmt->execute();
        $itemName = (string)($nameStmt->get_result()->fetch_assoc()['item_name'] ?? 'item');
        if (delete_inquiry_item_record($mysqli, $id, $itemId)) {
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'item',
                ($me['name'] ?? 'Someone') . ' removed item "' . $itemName . '".');
            flash_set('Item removed.');
        } else {
            flash_set('Item not found.', 'error');
        }
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#items');
        exit;
    }

    if (isset($_POST['delete_supplier_quote_id']) && can('supplier_quotes_manage') && $isOpen) {
        $quoteId = (int)$_POST['delete_supplier_quote_id'];
        $cur = $mysqli->prepare("SELECT inquiry_item_id, is_awarded, supplier_name, item_name FROM supplier_quotations WHERE id = ? AND inquiry_id = ?");
        $cur->bind_param('ii', $quoteId, $id);
        $cur->execute();
        $delQuote = $cur->get_result()->fetch_assoc();
        $del = $mysqli->prepare("DELETE FROM supplier_quotations WHERE id = ? AND inquiry_id = ?");
        $del->bind_param('ii', $quoteId, $id);
        $del->execute();
        if ($delQuote && (int)$delQuote['is_awarded'] === 1) {
            sync_item_admin_price($mysqli, (int)$delQuote['inquiry_item_id']);
        }
        attachments_forget($mysqli, 'supplier_quote', $quoteId);
        attachments_forget($mysqli, 'supplier_quote_admin', $quoteId);
        if ($del->affected_rows > 0) {
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'supplier_quotation',
                ($me['name'] ?? 'Someone') . ' removed the supplier quotation from ' . ($delQuote['supplier_name'] ?: 'a supplier') . ' for "' . ($delQuote['item_name'] ?? '') . '".');
        }
        flash_set($del->affected_rows > 0 ? 'Supplier quotation removed.' : 'That quotation no longer exists.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#supplier-quotes');
        exit;
    }

    // ── Delete a customer quotation of this inquiry ───────────
    if (isset($_POST['delete_quotation_id']) && can('quotes_manage')) {
        $delQ = (int)$_POST['delete_quotation_id'];
        $qs = $mysqli->prepare("SELECT quotation_no, status FROM customer_quotations WHERE id = ? AND inquiry_id = ?");
        $qs->bind_param('ii', $delQ, $id);
        $qs->execute();
        $delRow = $qs->get_result()->fetch_assoc();
        if (!$delRow) {
            flash_set('That quotation no longer exists.', 'error');
        } elseif ($delRow['status'] === 'Dispatched') {
            flash_set('A dispatched quotation cannot be deleted.', 'error');
        } else {
            try {
                $mysqli->begin_transaction();
                $d1 = $mysqli->prepare("DELETE FROM quotation_items WHERE quotation_id = ?");
                $d1->bind_param('i', $delQ);
                $d1->execute();
                $d2 = $mysqli->prepare("DELETE FROM customer_quotations WHERE id = ? AND inquiry_id = ?");
                $d2->bind_param('ii', $delQ, $id);
                $d2->execute();
                attachments_forget($mysqli, 'quotation', $delQ);
                $mysqli->commit();
                flash_set('Quotation ' . $delRow['quotation_no'] . ' deleted.');
            } catch (mysqli_sql_exception $ex) {
                $mysqli->rollback();
                flash_set('Could not delete the quotation: ' . $ex->getMessage(), 'error');
            }
        }
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#quotes');
        exit;
    }

    if (isset($_POST['award_supplier_quote_id']) && can('supplier_quotes_manage') && $isOpen) {
        $quoteId = (int)$_POST['award_supplier_quote_id'];
        $awardItemId = (int)($_POST['award_inquiry_item_id'] ?? 0);
        $clear = ($_POST['award_action'] ?? '') === 'clear';
        $fileError = null;
        $chk = $mysqli->prepare("SELECT id FROM supplier_quotations WHERE id = ? AND inquiry_id = ? AND inquiry_item_id = ?");
        $chk->bind_param('iii', $quoteId, $id, $awardItemId);
        $chk->execute();
        if ($chk->get_result()->fetch_assoc()) {
            award_supplier_quote($mysqli, $quoteId, $awardItemId, !$clear);
            // Admin "Use" also sets the product's price and message for staff.
            if (!$clear && is_admin() && isset($_POST['use_admin_price'])) {
                $clean = str_replace([',', ' '], '', trim((string)$_POST['use_admin_price']));
                $apPrice = ($clean !== '' && is_numeric($clean) && (float)$clean >= 0) ? (float)$clean : null;
                $apCur = strtoupper(trim((string)($_POST['use_admin_currency'] ?? '')));
                $apCur = is_app_currency($apCur) ? $apCur : null;
                $apMsg = trim((string)($_POST['use_admin_message'] ?? ''));
                $apMsg = $apMsg !== '' ? $apMsg : null;
                // Saved on this supplier's quote only; the product's authorised
                // price follows the quote that is in use.
                $sqUpd = $mysqli->prepare("UPDATE supplier_quotations SET admin_price = ?, admin_price_currency = ?, admin_message = ? WHERE id = ? AND inquiry_id = ?");
                $sqUpd->bind_param('dssii', $apPrice, $apCur, $apMsg, $quoteId, $id);
                $sqUpd->execute();
                $apRemovals = posted_removals();
                $apUpload = attachments_upload(posted_files('use_admin_attachment'), 'supplier_quotes', ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'msg'], MAX_ATTACHMENT_BYTES, attachments_kept_count($mysqli, 'supplier_quote_admin', $quoteId, $apRemovals));
                if ($apUpload['errors']) {
                    $fileError = 'The files were not attached: ' . implode(' ', $apUpload['errors']);
                } else {
                    attachments_remove($mysqli, 'supplier_quote_admin', $quoteId, $apRemovals);
                    attachments_link($mysqli, 'supplier_quote_admin', $quoteId, $apUpload['files'], (int)$me['id']);
                }
                $apUpd = $mysqli->prepare("UPDATE inquiry_items SET admin_price = ?, admin_price_currency = ?, admin_message = ? WHERE id = ? AND inquiry_id = ?");
                $apUpd->bind_param('dssii', $apPrice, $apCur, $apMsg, $awardItemId, $id);
                $apUpd->execute();
            } elseif ($clear) {
                // No quote in use any more, so the product has no authorised price.
                $apClr = $mysqli->prepare("UPDATE inquiry_items SET admin_price = NULL, admin_price_currency = NULL, admin_message = NULL WHERE id = ? AND inquiry_id = ?");
                $apClr->bind_param('ii', $awardItemId, $id);
                $apClr->execute();
            }
            if (is_admin()) {
                $mysqli->query("UPDATE inquiries SET new_quote_since_price = 0 WHERE id = " . $id);
            }
            $msg = $clear ? 'Supplier selection cleared. The lowest quotation will be used.' : 'Supplier quotation selected.';
            notify_inquiry_activity($mysqli, $id, (int)$me['id'], 'supplier_quotation', ($me['name'] ?? 'Someone') . ($clear
                ? ' cleared the selected supplier quotation.'
                : (is_admin() && isset($_POST['use_admin_price']) && trim((string)$_POST['use_admin_price']) !== ''
                    ? ' set the admin price on a supplier quotation.'
                    : ' selected a supplier quotation.')));
            if ($clear) {
                inquiry_auto_price($mysqli, $id, $me);  // keep the authorised total in step
            } elseif (is_admin() && inquiry_auto_price($mysqli, $id, $me)) {
                $msg .= ' Authorised price set - inquiry moved to Offer Submission.';
            } elseif (!is_admin()) {
                sync_item_admin_price($mysqli, $awardItemId);
            }
            flash_set($fileError ? $msg . ' ' . $fileError : $msg, $fileError ? 'error' : 'success');
        } else {
            flash_set('That quotation no longer exists.', 'error');
        }
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#supplier-quotes');
        exit;
    }

    // ── Workflow: Save Courier Tracking ─────────────────────────
    if (isset($_POST['save_tracking']) && $canStaff && $status === 'Offer Submitted' && $isStaffOrAdmin) {
        $ctn  = trim($_POST['courier_tracking_number'] ?? '');
        $cn   = trim($_POST['courier_name'] ?? '');
        $slipRemovals = posted_removals();
        $slips = attachments_upload(posted_files('courier_slip'), 'slips', ['jpg','jpeg','png','gif','pdf','tiff'], MAX_ATTACHMENT_BYTES, attachments_kept_count($mysqli, 'slip', $id, $slipRemovals));
        if ($slips['errors']) { flash_set('Slip upload failed: ' . implode(' ', $slips['errors']), 'error'); header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id); exit; }
        $stmt = $mysqli->prepare("UPDATE inquiries SET courier_tracking_number=?, courier_name=? WHERE id=?");
        $stmt->bind_param('ssi', $ctn, $cn, $id);
        $stmt->execute();
        attachments_remove($mysqli, 'slip', $id, $slipRemovals);
        attachments_link($mysqli, 'slip', $id, $slips['files'], (int)$me['id']);
        flash_set('Courier tracking saved.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Complete (→ Completed) ───────────────────────
    if (isset($_POST['complete']) && $canStaff && $status === 'Offer Submitted' && $isStaffOrAdmin) {
        $ctn = trim($_POST['courier_tracking_number'] ?? $inquiry['courier_tracking_number'] ?? '');
        if ($ctn === '') {
            flash_set('Please enter the courier tracking number before completing.', 'error');
            header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
            exit;
        }
        $now = date('Y-m-d H:i:s');
        $wm  = calculate_working_minutes($inquiry['receiving_date'] . ' 09:00:00', $now);
        $stmt = $mysqli->prepare("UPDATE inquiries SET courier_tracking_number=?, completion_date=?, completed_by=?, completed_working_minutes=?, status='Completed' WHERE id=?");
        $stmt->bind_param('ssiii', $ctn, $now, $me['id'], $wm, $id);
        $stmt->execute();
        log_status_change($mysqli, $id, $status, 'Completed', $me['id']);
        if ((int)($inquiry['assigned_to'] ?? 0) > 0) {
            notify_user($mysqli, (int)$inquiry['assigned_to'], $id, 'completed', [
                'system_ref_no'  => $inquiry['system_ref_no'],
                'inquiry_title'  => $inquiry['inquiry_title'],
                'working_minutes'=> format_minutes_as_hours($wm),
            ]);
        }
        notify_admins($mysqli, $id, 'completed', [
            'system_ref_no'  => $inquiry['system_ref_no'],
            'inquiry_title'  => $inquiry['inquiry_title'],
            'working_minutes'=> format_minutes_as_hours($wm),
        ], (int)$me['id']);
        flash_set('Inquiry marked as completed. Working time: ' . format_minutes_as_hours($wm));
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Staff start working on the inquiry ────────────
    if (isset($_POST['start_processing']) && $canStaff && !$canPricing && $isStaffOrAdmin && $status === 'Assigned') {
        advance_inquiry_status($mysqli, $id, 'Staff Processing', (int)$me['id']);
        flash_set('Inquiry moved to Staff Processing.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Staff ask the admin for a price ───────────────
    if (isset($_POST['request_price']) && $canStaff && !$canPricing && $isStaffOrAdmin
        && (in_array($status, ['Assigned', 'Staff Processing'], true) || (in_array($status, ['Price Awaiting', 'Priced'], true) && !empty($inquiry['new_quote_since_price'])))) {
        if ((int)inquiry_supplier_quote_stats($mysqli, $id)['quotes'] < 1) {
            flash_set('Record at least one supplier quotation before asking for a price.', 'error');
        } else {
            advance_inquiry_status($mysqli, $id, 'Price Awaiting', (int)$me['id'], true);
            $prq = $mysqli->prepare("UPDATE inquiries SET new_quote_since_price = 0, price_requested_by = ?, price_requested_at = NOW() WHERE id = ?");
            $prq->bind_param('ii', $me['id'], $id);
            $prq->execute();
            notify_roles($mysqli, 'inquiry_pricing', $id, get_template($mysqli, 'price_requested') ? 'price_requested' : 'work_completed', [
                'system_ref_no' => $inquiry['system_ref_no'],
                'staff_name'    => $me['name'],
            ]);
            flash_set('The admin has been notified. This inquiry is now waiting for a price.');
        }
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Staff ask for a cancellation ──────────────────
    if (isset($_POST['request_cancel']) && $canRequestCancel && $isStaffOrAdmin && $isOpen && !$cancelRequested) {
        $reason = trim($_POST['cancel_reason'] ?? '');
        if ($reason === '') {
            flash_set('Please enter the reason for the cancellation request.', 'error');
        } else {
            $stmt = $mysqli->prepare("UPDATE inquiries SET cancel_request_reason=?, cancel_requested_by=?, cancel_requested_at=NOW() WHERE id=?");
            $stmt->bind_param('sii', $reason, $me['id'], $id);
            $stmt->execute();
            notify_roles($mysqli, 'inquiry_cancel', $id, 'cancel_requested', [
                'system_ref_no' => $inquiry['system_ref_no'],
                'staff_name'    => $me['name'] ?? '',
                'reason'        => $reason,
            ]);
            flash_set('Cancellation request sent. The admin will decide whether to cancel this inquiry.');
        }
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Admin rejects a cancellation request ──────────
    if (isset($_POST['reject_cancel']) && $canCancel && $cancelRequested) {
        $requester = (int)($inquiry['cancel_requested_by'] ?? 0);
        $mysqli->query("UPDATE inquiries SET cancel_request_reason=NULL, cancel_requested_by=NULL, cancel_requested_at=NULL WHERE id=" . $id);
        if ($requester > 0) {
            notify_user($mysqli, $requester, $id, 'cancel_rejected', [
                'system_ref_no' => $inquiry['system_ref_no'],
                'staff_name'    => $me['name'] ?? '',
            ]);
        }
        flash_set('Cancellation request rejected. The inquiry stays open.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Cancel (admin) ────────────────────────────────
    if (isset($_POST['cancel']) && $canCancel && $isOpen) {
        $reason = trim($_POST['cancel_reason'] ?? '');
        if ($reason === '') {
            flash_set('Please enter the reason for cancelling this inquiry.', 'error');
            header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
            exit;
        }
        $stmt = $mysqli->prepare("UPDATE inquiries SET cancel_reason=?, status='Cancelled',
            cancel_request_reason=NULL, cancel_requested_by=NULL, cancel_requested_at=NULL WHERE id=?");
        $stmt->bind_param('si', $reason, $id);
        $stmt->execute();
        log_status_change($mysqli, $id, $status, 'Cancelled', $me['id']);
        $cancelVars = [
            'system_ref_no' => $inquiry['system_ref_no'],
            'staff_name'    => $me['name'] ?? '',
            'reason'        => $reason,
            'cancel_reason' => $reason,
        ];
        $tellUsers = array_filter([(int)($inquiry['assigned_to'] ?? 0), (int)($inquiry['cancel_requested_by'] ?? 0)]);
        foreach (array_unique($tellUsers) as $tellId) {
            if ($tellId !== (int)$me['id']) notify_user($mysqli, $tellId, $id, 'cancelled', $cancelVars);
        }
        flash_set('Inquiry cancelled.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Mark Not Completed by user (admin, manual) ─────────────
    if (isset($_POST['mark_not_completed']) && $canCancel && $isOpen) {
        $reason = trim($_POST['not_completed_reason'] ?? '');
        $stmt = $mysqli->prepare("UPDATE inquiries SET status='Not Completed by user' WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        log_status_change($mysqli, $id, $status, 'Not Completed by user', $me['id']);
        if ($reason !== '') {
            $noteStmt = $mysqli->prepare("INSERT INTO inquiry_notes (inquiry_id, user_id, note) VALUES (?,?,?)");
            $fullNote = "[NOT COMPLETED BY USER] " . $reason;
            $noteStmt->bind_param('iis', $id, $me['id'], $fullNote);
            $noteStmt->execute();
        }
        // Tell every assigned staff member (main + additional assignees).
        $tell = array_column($allAssignees, 'id');
        if ((int)($inquiry['assigned_to'] ?? 0) > 0) $tell[] = (int)$inquiry['assigned_to'];
        $ncVars = [
            'system_ref_no' => $inquiry['system_ref_no'],
            'staff_name'    => $me['name'] ?? '',
            'reason'        => $reason !== '' ? $reason : 'Not given',
        ];
        foreach (array_unique(array_map('intval', $tell)) as $tellId) {
            if ($tellId > 0 && $tellId !== (int)$me['id']) notify_user($mysqli, $tellId, $id, 'not_completed', $ncVars);
        }
        flash_set('Inquiry marked as Not Completed by user. Assigned staff have been notified.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Workflow: Reopen ────────────────────────────────────────
    if (isset($_POST['reopen']) && $canReopen && in_array($status, ['Completed', 'Cancelled', 'Not Completed by user'], true)) {
        $stmt = $mysqli->prepare("UPDATE inquiries SET status='Assigned',
            work_completed_at=NULL, completion_date=NULL, completed_by=NULL, completed_working_minutes=NULL,
            offer_submission_status='Not Submitted', offer_submitted_at=NULL, delivery_method=NULL,
            courier_name=NULL, courier_tracking_number=NULL, courier_slip_path=NULL,
            price_authorized_at=NULL, price_authorized_by=NULL, authorized_price=NULL, authorized_price_unit=NULL, pricing_instructions=NULL, cancel_reason=NULL,
            completion_result=NULL, cancel_request_reason=NULL, cancel_requested_by=NULL, cancel_requested_at=NULL
            WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        attachments_forget($mysqli, 'slip', $id);
        log_status_change($mysqli, $id, $status, 'Assigned', $me['id']);
        if ((int)($inquiry['assigned_to'] ?? 0) > 0) {
            notify_user($mysqli, (int)$inquiry['assigned_to'], $id, 'assignment', [
                'user_name'    => $inquiry['assigned_name'],
                'system_ref_no'=> $inquiry['system_ref_no'],
                'inquiry_title'=> $inquiry['inquiry_title'],
                'closing_date' => $inquiry['closing_date'] ? date('d M Y H:i', strtotime($inquiry['closing_date'])) : 'Not set',
            ]);
        }
        flash_set('Inquiry reopened and moved back to Assigned.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Completion result (after completion) ────────────────────
    if (isset($_POST['set_completion_result']) && $canReopen && $status === 'Completed') {
        $allowed = ['Rejected Financial', 'Accepted Financial', 'Accepted', 'Rejected'];
        $result = trim((string)($_POST['completion_result'] ?? ''));
        if (!in_array($result, $allowed, true)) {
            flash_set('Please select a valid status.', 'error');
        } else {
            $stmt = $mysqli->prepare("UPDATE inquiries SET completion_result=? WHERE id=?");
            $stmt->bind_param('si', $result, $id);
            $stmt->execute();
            $inquiry['completion_result'] = $result;
            flash_set('Inquiry status updated.');
        }
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Set Pending Clarification (admin) ───────────────────────
    if (isset($_POST['set_clarification']) && $canClarify && $isOpen) {
        $reason = trim($_POST['clarification_reason'] ?? '');
        $stmt = $mysqli->prepare("UPDATE inquiries SET status='Pending Clarification' WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        log_status_change($mysqli, $id, $status, 'Pending Clarification', $me['id']);
        if ($reason !== '') {
            $noteStmt = $mysqli->prepare("INSERT INTO inquiry_notes (inquiry_id, user_id, note) VALUES (?,?,?)");
            $fullNote = "[CLARIFICATION REQUESTED] " . $reason;
            $noteStmt->bind_param('iis', $id, $me['id'], $fullNote);
            $noteStmt->execute();
        }
        flash_set('Inquiry set to Pending Clarification.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Resume from Clarification (admin) ───────────────────────
    if (isset($_POST['resume_processing']) && $canClarify && $status === 'Pending Clarification') {
        $newStatus = (int)inquiry_supplier_quote_stats($mysqli, $id)['quotes'] > 0 ? 'Staff Processing' : 'Assigned';
        set_inquiry_status($mysqli, $id, $newStatus, $me['id']);
        flash_set('Inquiry resumed to ' . $newStatus . '.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }

    // ── Follow-up done ─────────────────────────────────────────
    if (isset($_POST['follow_up_done'])) {
        $noteId = (int)$_POST['follow_up_done'];
        $upd = $mysqli->prepare("UPDATE inquiry_notes SET follow_up_done = 1 WHERE id = ? AND inquiry_id = ?");
        $upd->bind_param('ii', $noteId, $id);
        $upd->execute();
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id . '#notes');
        exit;
    }
}

// Refresh notes (with follow-up flags)
$notesStmt = $mysqli->prepare("SELECT n.*, u.name AS author_name, u.role AS author_role FROM inquiry_notes n JOIN users u ON u.id = n.user_id WHERE n.inquiry_id = ? ORDER BY n.created_at DESC");
$notesStmt->bind_param('i', $id);
$notesStmt->execute();
$notes = $notesStmt->get_result();

// Customer quotations
$quoteStmt = $mysqli->prepare("SELECT cq.* FROM customer_quotations cq WHERE cq.inquiry_id = ? ORDER BY cq.id DESC");
$quoteStmt->bind_param('i', $id);
$quoteStmt->execute();
$quotations = $quoteStmt->get_result();

// Supplier quotations, per product
$supplierQuoteStats = inquiry_supplier_quote_stats($mysqli, $id);
$supplierQuoteGroups = inquiry_supplier_quotes($mysqli, $id);
$itemOptionsStmt = $mysqli->prepare("SELECT id, item_name, specification, admin_price, admin_price_currency, admin_message FROM inquiry_items WHERE inquiry_id = ? ORDER BY id");
$itemOptionsStmt->bind_param('i', $id);
$itemOptionsStmt->execute();
$quoteItemOptions = $itemOptionsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$sqStmt = $mysqli->prepare(
    "SELECT sq.id AS quote_id, sq.inquiry_item_id, sq.quoted_price, sq.currency, sq.price_basis,
            sq.unit AS quote_unit, sq.is_awarded, sq.attachment_path, sq.item_name AS quote_item_name,
            sq.technical_compliance, sq.notes, sq.admin_price, sq.admin_attachment_path, sq.admin_price_currency, sq.admin_message,
            COALESCE(s.name, sq.supplier_name) AS supplier_display_name,
            ii.item_name, COALESCE(sq.quantity, ii.quantity) AS quantity, ii.unit AS item_unit,
            qb.name AS quoted_by_name, sq.quoted_at
       FROM supplier_quotations sq
       JOIN inquiry_items ii ON ii.id = sq.inquiry_item_id AND ii.inquiry_id = sq.inquiry_id
       LEFT JOIN suppliers s ON s.id = sq.supplier_id
       LEFT JOIN users qb ON qb.id = sq.quoted_by
      WHERE sq.inquiry_id = ? AND sq.inquiry_item_id IS NOT NULL
      ORDER BY sq.id ASC"
);
$sqStmt->bind_param('i', $id);
$sqStmt->execute();
$supplierQuoteRows = $sqStmt->get_result()->fetch_all(MYSQLI_ASSOC);
// Comparison-sheet layout: one block per supplier (in the order they were
// first recorded), each listing that supplier's products.
$supplierQuoteBlocks = [];
foreach ($supplierQuoteRows as $sqRow) {
    $sName = trim((string)($sqRow['supplier_display_name'] ?? ''));
    if ($sName === '') $sName = 'Unknown supplier';
    $sKey = strtolower($sName);
    $supplierQuoteBlocks[$sKey]['name'] = $sName;
    $supplierQuoteBlocks[$sKey]['rows'][] = $sqRow;
}
foreach ($supplierQuoteBlocks as &$block) {
    usort($block['rows'], fn($a, $b) => [(int)$a['inquiry_item_id'], (int)$a['quote_id']] <=> [(int)$b['inquiry_item_id'], (int)$b['quote_id']]);
}
unset($block);
$firstSupplierItemId = inquiry_first_item_without_quote($mysqli, $id) ?: inquiry_first_item_id($mysqli, $id);

// Costing
$costStmt = $mysqli->prepare("SELECT * FROM costings WHERE inquiry_id = ?");
$costStmt->bind_param('i', $id);
$costStmt->execute();
$costing = $costStmt->get_result()->fetch_assoc();

// Single source of truth for "what happens next", so the answer is identical
// wherever it is asked.
$nextStep = inquiry_next_step($mysqli, $inquiry, (int)$me['id']);

$stageOrder = inquiry_stage_order();
?>

<div class="view-wrapper">
    <div class="view-header">
        <div class="header-main">
            <div class="title-badge-group">
                <span class="ref-tag"><?= h(inquiry_ref($inquiry)) ?></span>
                <span class="status-pill <?= status_class($status) ?>"><?= h($status) ?></span>
                <?php if ($status === 'Completed' && $inquiry['authorized_price'] !== null): ?>
                    <span class="status-pill status-completed"><?= h(money((float)$inquiry['authorized_price'])) ?> <?= h($inquiry['currency']) ?><?= !empty($inquiry['authorized_price_unit']) ? ' / ' . h($inquiry['authorized_price_unit']) : '' ?></span>
                <?php endif; ?>
                <?php if ($status === 'Cancelled' && $inquiry['cancel_reason']): ?>
                    <span class="status-pill status-cancelled">Cancelled: <?= h($inquiry['cancel_reason']) ?></span>
                <?php endif; ?>
                <?php if ($inquiry['inquiry_type']): ?>
                    <span class="status-pill status-staff-processing"><?= h($inquiry['inquiry_type']) ?></span>
                <?php endif; ?>
                <?php if (!empty($inquiry['completion_result'])): ?>
                    <span class="status-pill <?= in_array($inquiry['completion_result'], ['Accepted', 'Accepted Financial'], true) ? 'status-completed' : 'status-cancelled' ?>"><?= h($inquiry['completion_result']) ?></span>
                <?php endif; ?>
            </div>
            <h1 class="view-title"><?= h($inquiry['inquiry_title']) ?></h1>
            <div class="inquiry-summary-line">
                <?php if ($canSeeCustomer): ?>
                    <span><span class="text-muted">Customer:</span> <strong><?= h($inquiry['customer_name'] ?? '-') ?></strong></span>
                <?php endif; ?>
                <span>
                    <span class="text-muted">Closing:</span>
                    <span class="deadline-badge <?= $remaining['class'] ?>"><?= $inquiry['closing_date'] ? h(date('d M Y H:i', strtotime($inquiry['closing_date']))) : 'Not set' ?></span>
                    <small class="text-muted"><?= $remaining['label'] ?></small>
                </span>
                <span>
                    <span class="text-muted">Assignment Closing:</span>
                    <strong><?= !empty($inquiry['assignment_closing_date']) ? h(date('d M Y H:i', strtotime($inquiry['assignment_closing_date']))) : 'Not set' ?></strong>
                </span>
            </div>
        </div>
        <div class="header-quick-actions">
            <a href="<?= APP_URL ?>/inquiries/list.php" class="btn btn-outline btn-sm">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
            </a>
            <details class="more-actions">
                <summary class="btn btn-outline btn-sm">More &#9662;</summary>
                <div class="more-actions-panel actions-stack">

                        <?php if ($canEdit): ?>
                            <a class="btn btn-outline btn-block" href="<?= APP_URL ?>/inquiries/edit.php?id=<?= $id ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit Inquiry</a>
                        <?php endif; ?>

                        <?php if ($canSubAssign && in_array($status, ['Inquiry Received', 'Assigned', 'Staff Processing', 'Pending Clarification'], true)): ?>
                            <a class="btn btn-primary btn-block" href="<?= APP_URL ?>/inquiries/assign.php?id=<?= $id ?>"><?= $status === 'Inquiry Received' ? 'Assign to Employee' : 'Re-assign / Change Closing' ?></a>
                        <?php endif; ?>



                        <?php /* Legacy: inquiries already in Offer Submitted before dispatch auto-completed. */ ?>
                        <?php if ($canStaff && $status === 'Offer Submitted' && $isStaffOrAdmin): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle">Save Courier Tracking</summary>
                            <form method="post" class="clarify-form" enctype="multipart/form-data">
                                <?= csrf_field() ?>
                                <input type="hidden" name="save_tracking" value="1">
                                <label>Courier Tracking Number *</label>
                                <input type="text" name="courier_tracking_number" value="<?= h($inquiry['courier_tracking_number'] ?? '') ?>" placeholder="Tracking number">
                                <label>Courier Name</label>
                                <input type="text" name="courier_name" value="<?= h($inquiry['courier_name'] ?? '') ?>" placeholder="e.g. DHL">
                                <label>Courier Slip (optional)</label>
                                <?= attachment_picker('courier_slip', '.jpg,.jpeg,.png,.gif,.pdf,.tiff', attachment_files($mysqli, 'slip', $id)) ?>
                                <button class="btn btn-primary btn-sm btn-block" type="submit">Save Tracking</button>
                            </form>
                        </details>

                        <form method="post" style="margin-top:8px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="complete" value="1">
                            <input type="hidden" name="courier_tracking_number" value="<?= h($inquiry['courier_tracking_number'] ?? '') ?>">
                            <button class="btn btn-success btn-block" type="submit">Mark Completed</button>
                        </form>
                        <?php endif; ?>

                        <?php if ($status === 'Price Awaiting'): ?>
                        <div class="alert" style="margin-top:8px;">
                            <?= $canPricing ? '<strong>Price awaiting:</strong> staff have asked for a price. Set it in the Supplier Quotes tab.' : 'The admin has been notified and the price is awaited.' ?>
                            <?php if (!empty($inquiry['price_requested_name'])): ?>
                                <small style="display:block;margin-top:4px;">Requested by <strong><?= h($inquiry['price_requested_name']) ?></strong><?= !empty($inquiry['price_requested_at']) ? ' on ' . h(date('d M Y H:i', strtotime($inquiry['price_requested_at']))) : '' ?></small>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($cancelRequested && $isOpen && ($canCancel || $canRequestCancel)): ?>
                        <div class="alert alert-error" style="margin-top:8px;">
                            <strong>Cancellation requested</strong>
                            <?php if (!empty($inquiry['cancel_requested_at'])): ?>
                                <small style="display:block;"><?= h(date('d M Y H:i', strtotime($inquiry['cancel_requested_at']))) ?></small>
                            <?php endif; ?>
                            <div style="margin-top:4px;"><?= nl2br(h($inquiry['cancel_request_reason'])) ?></div>
                            <?php if ($canCancel): ?>
                                <form method="post" style="margin-top:8px;" onsubmit="return confirm('Cancel this inquiry with the reason given in the request?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="cancel" value="1">
                                    <input type="hidden" name="cancel_reason" value="<?= h($inquiry['cancel_request_reason']) ?>">
                                    <button class="btn btn-danger btn-sm btn-block" type="submit">Approve &amp; Cancel Inquiry</button>
                                </form>
                                <form method="post" style="margin-top:6px;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="reject_cancel" value="1">
                                    <button class="btn btn-outline btn-sm btn-block" type="submit">Reject Request</button>
                                </form>
                            <?php else: ?>
                                <small style="display:block; margin-top:6px;">Waiting for the admin to decide.</small>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($canCancel && $isOpen): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle btn-danger-text">Cancel Inquiry</summary>
                            <form method="post" class="clarify-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="cancel" value="1">
                                <textarea name="cancel_reason" required rows="4" placeholder="Explain in detail why this inquiry is being cancelled"></textarea>
                                <button class="btn btn-danger btn-sm btn-block" type="submit">Confirm Cancel</button>
                            </form>
                        </details>
                        <?php elseif ($canRequestCancel && $isStaffOrAdmin && $isOpen && !$cancelRequested): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle btn-danger-text">Request Cancellation</summary>
                            <form method="post" class="clarify-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="request_cancel" value="1">
                                <textarea name="cancel_reason" required rows="4" placeholder="Explain in detail why this inquiry should be cancelled"></textarea>
                                <button class="btn btn-danger btn-sm btn-block" type="submit">Send Request to Admin</button>
                            </form>
                        </details>
                        <?php endif; ?>

                        <?php if ($canCancel && $isOpen): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle btn-danger-text">Mark Not Completed by User</summary>
                            <form method="post" class="clarify-form" onsubmit="return confirm('Mark this inquiry as Not Completed by user?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="mark_not_completed" value="1">
                                <textarea name="not_completed_reason" rows="2" placeholder="Reason (optional)"></textarea>
                                <button class="btn btn-danger btn-sm btn-block" type="submit">Set Not Completed by User</button>
                            </form>
                        </details>
                        <?php endif; ?>

                        <?php if ($canReopen && in_array($status, ['Completed', 'Cancelled', 'Not Completed by user'], true)): ?>
                        <form method="post" onsubmit="return confirm('Reopen this inquiry? It will be returned to Assigned status and previous pricing/submission data will be cleared.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="reopen" value="1">
                            <button class="btn btn-outline btn-block" type="submit">Reopen Inquiry</button>
                        </form>
                        <?php endif; ?>

                        <?php if ($status === 'Completed' && $canReopen): ?>
                        <details class="clarification-accordion" style="margin-top:8px;">
                            <summary class="btn-clarify-toggle">Set Completion Status<?= !empty($inquiry['completion_result']) ? ' (' . h($inquiry['completion_result']) . ')' : '' ?></summary>
                            <form method="post" class="clarify-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="set_completion_result" value="1">
                                <label style="display:block;margin-bottom:6px;font-size:.85rem;color:var(--text-muted);">Status</label>
                                <select name="completion_result" class="form-control" required>
                                    <option value="">Select status...</option>
                                    <?php foreach (['Rejected Financial', 'Accepted Financial', 'Accepted', 'Rejected'] as $opt): ?>
                                        <option value="<?= h($opt) ?>" <?= ($inquiry['completion_result'] ?? '') === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="btn btn-primary btn-sm btn-block" type="submit" style="margin-top:8px;">Save Status</button>
                            </form>
                        </details>
                        <?php endif; ?>

                        <?php if ($canDelete): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle btn-danger-text">Delete Inquiry</summary>
                            <form method="post" class="clarify-form" onsubmit="return confirm('Permanently delete this inquiry and ALL related records (items, notes, supplier quotes, quotations and costing)? This cannot be undone.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="delete_inquiry" value="1">
                                <p class="text-muted" style="font-size:0.85rem; margin:0 0 8px;">This removes the inquiry and everything linked to it, including uploaded files, permanently.</p>
                                <button class="btn btn-danger btn-sm btn-block" type="submit">Delete Inquiry Permanently</button>
                            </form>
                        </details>
                        <?php endif; ?>

                        <?php if ($canClarify && $isOpen && $status !== 'Pending Clarification'): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle">Set Pending Clarification</summary>
                            <form method="post" class="clarify-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="set_clarification" value="1">
                                <textarea name="clarification_reason" rows="2" placeholder="What needs clarification?"></textarea>
                                <button class="btn btn-secondary btn-sm btn-block" type="submit">Set Clarification Status</button>
                            </form>
                        </details>
                        <?php endif; ?>

                        <?php if ($canClarify && $status === 'Pending Clarification'): ?>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="resume_processing" value="1">
                            <button class="btn btn-primary btn-block" type="submit">Resume Processing</button>
                        </form>
                        <?php endif; ?>

                        <?php if (!is_terminal_status($status) && $isOpen && $status !== 'Pending Clarification'): ?>
                        <details class="clarification-accordion">
                            <summary class="btn-clarify-toggle">Need Clarification?</summary>
                            <form method="post" class="clarify-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="request_clarification" value="1">
                                <textarea name="clarification_text" required rows="3" placeholder="What needs clarification?"></textarea>
                                <button class="btn btn-danger btn-sm btn-block" type="submit">Submit Request</button>
                            </form>
                        </details>
                        <?php endif; ?>

                        <?php if (can('supplier_quotes_manage') && $isOpen): ?>
                            <?php $sqUrl = $firstSupplierItemId ? APP_URL . '/supplier_quotes/record.php?inquiry_item_id=' . $firstSupplierItemId . '&return_to=inquiry' : APP_URL . '/inquiries/view.php?id=' . $id . '#items'; ?>
                            <a class="btn btn-block <?= ($nextStep['key'] ?? '') === 'supplier_quotes' ? 'btn-primary' : 'btn-outline' ?>" href="<?= h($sqUrl) ?>">Record Supplier Quotations</a>
                        <?php endif; ?>

                        <?php if (can('costing_manage') && $isOpen): ?>
                            <a class="btn btn-outline btn-block" href="<?= APP_URL ?>/costing/create.php?inquiry_id=<?= $id ?>"><?= $costing ? 'Update Costing' : 'Add Costing' ?></a>
                        <?php endif; ?>

                        <?php if (can('quotes_manage') && $isOpen && (in_array($status, ['Priced', 'Offer Submitted'], true) || $quotations->num_rows > 0)): ?>
                            <a class="btn btn-block <?= ($nextStep['key'] ?? '') === 'quotation' ? 'btn-primary' : 'btn-outline' ?>" href="<?= APP_URL ?>/quotations/create.php?inquiry_id=<?= $id ?>">Offer Submission</a>
                        <?php endif; ?>
                </div>
            </details>
        </div>
    </div>

    <div class="detail-layout" style="grid-template-columns:minmax(0,1fr);">
        <div class="detail-main">
            <!-- ── Next step ────────────────────────────────────────
                 The page used to present a flat wall of equally-weighted
                 buttons with nothing saying which one mattered. This names
                 the one thing to do, and says plainly when it is somebody
                 else's move. -->
            <?php if ($nextStep):
                $canRequestPrice = $canStaff && !$canPricing && $isStaffOrAdmin && (int)$supplierQuoteStats['quotes'] > 0
                    && (in_array($status, ['Assigned', 'Staff Processing'], true) || (in_array($status, ['Price Awaiting', 'Priced'], true) && !empty($inquiry['new_quote_since_price'])));
            ?>
            <div class="card next-step-card next-step-<?= $nextStep['blocked'] ? 'waiting' : 'action' ?>" style="padding:14px 16px; margin-bottom:10px;">
                <div class="d-label" style="margin-bottom:2px;">Next step</div>
                <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; justify-content:space-between;">
                    <strong style="font-size:1.1rem;"><?= h($nextStep['label']) ?></strong>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <?php if ($nextStep['cta'] && $nextStep['url']): ?>
                            <a class="btn btn-primary next-step-btn" href="<?= h($nextStep['url']) ?>"><?= h($nextStep['cta']) ?> &rarr;</a>
                        <?php elseif ($nextStep['blocked'] && !$canRequestPrice): ?>
                            <span class="status-pill status-assigned" style="font-size:0.75rem;">waiting for someone else</span>
                        <?php endif; ?>
                        <?php if ($canStaff && !$canPricing && $isStaffOrAdmin && $status === 'Assigned'): ?>
                            <form method="post" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="start_processing" value="1">
                                <button class="btn btn-primary" type="submit">Staff Processing</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($canRequestPrice): ?>
                            <form method="post" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="request_price" value="1">
                                <button class="btn btn-primary" type="submit">Notify Admin for Price</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($nextStep['detail']): ?>
                    <p class="text-muted" style="margin:6px 0 0; font-size:0.88rem;"><?= h($nextStep['detail']) ?></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- ── Workflow progress bar ─────────────────────────── -->
            <?php if (!$isOpen && !in_array($status, ['Pending Clarification'], true)): ?>
            <div class="card" style="padding:12px 16px; margin-bottom:10px;">
                <span class="d-label" style="margin-right:8px;">Workflow:</span>
                <?php foreach ($stageOrder as $ix => $st): ?>
                    <?php
                        $pos = array_search($status, $stageOrder);
                        $reached = $pos !== false && $ix <= $pos;
                    ?>
                    <span class="status-pill <?= $reached ? status_class($st) : 'status-pill-muted' ?>" style="margin-right:4px; font-size:0.78em;">
                        <?= $ix + 1 ?>. <?= h($st) ?>
                    </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div class="card tabbed-card">
                <div class="tab-header">
                    <button class="tab-btn active" onclick="switchTab(event, 'tab-details')">Details</button>
                    <button class="tab-btn" onclick="switchTab(event, 'tab-items')">Items <span class="tab-count"><?= $inquiryItems->num_rows ?></span></button>
                    <button class="tab-btn" onclick="switchTab(event, 'tab-supplier-quotes')">Supplier Quotes <span class="tab-count"><?= count($supplierQuoteBlocks) ?></span></button>
                    <button class="tab-btn" onclick="switchTab(event, 'tab-quotes')">Quotations <span class="tab-count"><?= $quotations->num_rows ?></span></button>
                    <button class="tab-btn" onclick="switchTab(event, 'tab-costing')">Costing</button>
                    <button class="tab-btn" onclick="switchTab(event, 'tab-notes')">Messages <span class="tab-count"><?= $notes->num_rows ?></span></button>
                    <button class="tab-btn" onclick="switchTab(event, 'tab-history')">History</button>
                </div>

                <div class="tab-content-wrapper">
                    <!-- ── Details Tab ───────────────────────────── -->
                    <div id="tab-details" class="tab-pane active">
                        <div class="grid-details">
                            <?php if ($canSeeCustomer): ?>
                            <div class="detail-item">
                                <span class="d-label">Customer</span>
                                <span class="d-val"><?= h($inquiry['customer_name'] ?? '-') ?></span>
                            </div>
                            <?php endif; ?>
                            <div class="detail-item">
                                <span class="d-label">Product Category</span>
                                <span class="d-val"><?= h($inquiry['product_category'] ?: '-') ?></span>
                            </div>
                            <?php if ($canSeeReceived): ?>
                            <div class="detail-item">
                                <span class="d-label">Receiving Date</span>
                                <span class="d-val"><?= h($inquiry['receiving_date']) ?></span>
                            </div>
                            <?php endif; ?>
                            <div class="detail-item">
                                <span class="d-label">Department</span>
                                <span class="d-val"><?= h($inquiry['department'] ?: '-') ?></span>
                            </div>
                            <?php if ($inquiry['tender_reference_no']): ?>
                            <div class="detail-item">
                                <span class="d-label">Reference No.</span>
                                <span class="d-val"><?= h($inquiry['tender_reference_no']) ?></span>
                            </div>
                            <?php endif; ?>
                            <div class="detail-item">
                                <span class="d-label">Closing Date</span>
                                <span class="d-val">
                                    <span class="deadline-badge <?= $remaining['class'] ?>">
                                        <?= $inquiry['closing_date'] ? h(date('d M Y H:i', strtotime($inquiry['closing_date']))) : 'Not set' ?>
                                    </span>
                                    <span style="margin-left:6px; font-size:0.82em; color:var(--text-muted);"><?= $remaining['label'] ?></span>
                                </span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Currency</span>
                                <span class="d-val"><?= h($inquiry['currency']) ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Responsible Employee(s)</span>
                                <span class="d-val">
                                    <?php if (!empty($allAssignees)): ?>
                                        <?php foreach ($allAssignees as $aa): ?>
                                            <div style="margin-bottom:6px;">
                                                <span class="user-chip"><span class="user-avatar-sm"><?= strtoupper(substr($aa['name'], 0, 1)) ?></span> <?= h($aa['name']) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php elseif (!empty($inquiry['assigned_name'])): ?>
                                        <span class="user-chip"><span class="user-avatar-sm"><?= strtoupper(substr($inquiry['assigned_name'], 0, 1)) ?></span> <?= h($inquiry['assigned_name']) ?></span>
                                        <?php if ($inquiry['assigned_designation']): ?>
                                            <br><small class="text-muted"><?= h($inquiry['assigned_designation']) ?></small>
                                        <?php endif; ?>
                                        <?php if ($inquiry['assigned_email']): ?>
                                            <br><small class="text-muted"><?= h($inquiry['assigned_email']) ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted italic">Unassigned</span>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Assigned Date</span>
                                <span class="d-val"><?= $inquiry['assigned_date'] ? h(date('d M Y H:i', strtotime($inquiry['assigned_date']))) : '-' ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Assignment Closing Date</span>
                                <span class="d-val"><?= !empty($inquiry['assignment_closing_date']) ? h(date('d M Y H:i', strtotime($inquiry['assignment_closing_date']))) : '-' ?></span>
                            </div>

                            <?php if (can('inquiry_view_all')): ?>
                                <div class="detail-item">
                                    <span class="d-label">Original Inquiry No.</span>
                                    <span class="d-val"><?= h($inquiry['original_inquiry_no'] ?: '-') ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="d-label">Inquiry Type</span>
                                    <span class="d-val"><?= h($inquiry['inquiry_type'] ?: '-') ?></span>
                                </div>
                            <?php endif; ?>

                            <?php if ($canSeeBuyer && ($inquiry['buyer_contact_person'] || $inquiry['buyer_email'] || $inquiry['buyer_phone'])): ?>
                            <div class="detail-item" style="grid-column: 1 / -1;">
                                <span class="d-label">Buyer Contact (as per inquiry)</span>
                                <span class="d-val">
                                    <?= h($inquiry['buyer_contact_person'] ?: '') ?>
                                    <?= $inquiry['buyer_email'] ? ' — ' . h($inquiry['buyer_email']) : '' ?>
                                    <?= $inquiry['buyer_phone'] ? ' — ' . h($inquiry['buyer_phone']) : '' ?>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($inquiry['attachment_path']): ?>
                        <div class="attachments-box">
                            <span class="d-label">Attached Documents</span>
                            <div class="attach-pills">
                                <?php foreach (attachment_files($mysqli, 'attachment', (int)$inquiry['id']) as $af): ?>
                                    <a href="<?= h($af['url']) ?>" class="file-pill"><?= h($af['name']) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($inquiry['work_completed_at']): ?>
                        <div class="grid-details" style="margin-top:10px;">
                            <div class="detail-item">
                                <span class="d-label">Work Completed</span>
                                <span class="d-val"><?= h(date('d M Y H:i', strtotime($inquiry['work_completed_at']))) ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Supplier Quotations</span>
                                <span class="d-val"><?= $inquiry['quotations_received'] !== null ? (int)$inquiry['quotations_received'] : '-' ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Technical Compliance</span>
                                <span class="d-val"><?= h($inquiry['technical_compliance_status']) ?></span>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($inquiry['authorized_price'] !== null): ?>
                        <div class="grid-details" style="margin-top:10px;">
                            <div class="detail-item">
                                <span class="d-label">Authorized Price</span>
                                <span class="d-val"><strong><?= h(money((float)$inquiry['authorized_price'])) ?> <?= h($inquiry['currency']) ?><?= !empty($inquiry['authorized_price_unit']) ? ' / ' . h($inquiry['authorized_price_unit']) : '' ?></strong></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Authorized By</span>
                                <span class="d-val"><?= h($inquiry['priced_by_name'] ?? '-') ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Pricing Date</span>
                                <span class="d-val"><?= $inquiry['price_authorized_at'] ? h(date('d M Y H:i', strtotime($inquiry['price_authorized_at']))) : '-' ?></span>
                            </div>
                            <?php if (!empty($inquiry['pricing_instructions'])): ?>
                            <div class="detail-item" style="grid-column:1 / -1;">
                                <span class="d-label">Other Instructions</span>
                                <span class="d-val"><?= nl2br(h($inquiry['pricing_instructions'])) ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($inquiry['offer_submitted_at']): ?>
                        <div class="grid-details" style="margin-top:10px;">
                            <div class="detail-item">
                                <span class="d-label">Offer Submitted</span>
                                <span class="d-val"><?= h(date('d M Y H:i', strtotime($inquiry['offer_submitted_at']))) ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Delivery Method</span>
                                <span class="d-val"><?= h($inquiry['delivery_method'] ?: '-') ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Courier / Tracking</span>
                                <span class="d-val">
                                    <?= h($inquiry['courier_name'] ?: '') ?><?= $inquiry['courier_name'] && $inquiry['courier_tracking_number'] ? ' — ' : '' ?><?= h($inquiry['courier_tracking_number'] ?: '-') ?>
                                </span>
                            </div>
                            <?php if ($inquiry['courier_slip_path']): ?>
                            <div class="detail-item">
                                <span class="d-label">Courier Slip</span>
                                <span class="d-val">
                                    <?php foreach (attachment_files($mysqli, 'slip', (int)$inquiry['id']) as $sf): ?>
                                        <a href="<?= h($sf['url']) ?>" style="display:block;"><?= h($sf['name']) ?></a>
                                    <?php endforeach; ?>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if ($inquiry['completion_date']): ?>
                        <div class="grid-details" style="margin-top:10px;">
                            <div class="detail-item">
                                <span class="d-label">Completion Date</span>
                                <span class="d-val"><?= h(date('d M Y H:i', strtotime($inquiry['completion_date']))) ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Completed By</span>
                                <span class="d-val"><?= h($inquiry['completed_by_name'] ?? '-') ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Working Hours Used</span>
                                <span class="d-val"><?= $inquiry['completed_working_minutes'] !== null ? format_minutes_as_hours((int)$inquiry['completed_working_minutes']) : '-' ?></span>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($inquiry['cancel_reason']): ?>
                        <div class="text-sections" style="margin-top:10px;">
                            <div class="text-block">
                                <span class="d-label">Cancel Reason</span>
                                <div class="text-content"><?= nl2br(h($inquiry['cancel_reason'])) ?></div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="text-sections" style="margin-top:10px;">
                            <div class="text-block">
                                <span class="d-label">Description</span>
                                <div class="text-content"><?= nl2br(h($inquiry['description'] ?: 'No description provided.')) ?></div>
                            </div>
                        </div>
                    </div>

                    <!-- ── Items Tab ──────────────────────────────── -->
                    <div id="tab-items" class="tab-pane">
                        <div class="table-container">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Item Name</th>
                                        <th>Specification</th>
                                        <th>Qty</th>
                                        <th>Unit</th>
                                        <th>Required Make</th>
                                        <th>Required Origin</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($inquiryItems->num_rows === 0): ?>
                                        <tr><td colspan="7" class="text-center empty-state">No items added yet.</td></tr>
                                    <?php endif; ?>
                                    <?php while ($it = $inquiryItems->fetch_assoc()): ?>
                                    <tr>
                                        <td><strong><?= h($it['item_name']) ?></strong></td>
                                        <td><?= h($it['specification'] ?: '-') ?></td>
                                        <td><?= h(money((float)$it['quantity'])) ?></td>
                                        <td><?= h($it['unit'] ?: '-') ?></td>
                                        <td><?= h($it['required_make'] ?: '-') ?></td>
                                        <td><?= h($it['required_origin'] ?: '-') ?></td>
                                        <td class="text-right text-nowrap">
                                            <?php if (($canManageItems || $canAddItems) && $isOpen): ?>
                                            <button type="button" class="btn btn-outline btn-sm" onclick="var r=document.getElementById('item-edit-<?= (int)$it['id'] ?>'); r.hidden=!r.hidden;">Edit</button>
                                            <?php endif; ?>
                                            <?php if ($canManageItems || ($canAddItems && $isOpen)): ?>
                                            <form method="post" style="display:inline;" onsubmit="return confirm('Remove this item and its supplier quotes?');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="delete_item" value="<?= (int)$it['id'] ?>">
                                                <button class="btn btn-outline btn-sm" type="submit">Remove</button>
                                            </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php if (($canManageItems || $canAddItems) && $isOpen): ?>
                                    <tr id="item-edit-<?= (int)$it['id'] ?>" hidden>
                                        <td colspan="7">
                                            <form method="post">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="edit_item" value="<?= (int)$it['id'] ?>">
                                                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                                    <input type="text" name="item_name" value="<?= h($it['item_name']) ?>" placeholder="Item name *" required style="flex:2;">
                                                    <input type="text" name="item_spec" value="<?= h($it['specification'] ?? '') ?>" placeholder="Specification" style="flex:2;">
                                                    <input type="number" step="any" min="0" name="item_qty" value="<?= h(qty_input_value($it['quantity'])) ?>" placeholder="Qty" required style="flex:1;">
                                                    <input type="text" name="item_unit" value="<?= h($it['unit'] ?? '') ?>" placeholder="Unit" style="flex:1;">
                                                    <input type="text" name="item_make" value="<?= h($it['required_make'] ?? '') ?>" placeholder="Make" style="flex:1;">
                                                    <input type="text" name="item_origin" value="<?= h($it['required_origin'] ?? '') ?>" placeholder="Origin" style="flex:1;">
                                                </div>
                                                <div style="margin-top:8px; display:flex; gap:8px;">
                                                    <button class="btn btn-primary btn-sm" type="submit">Save</button>
                                                    <button class="btn btn-outline btn-sm" type="button" onclick="this.closest('tr').hidden=true;">Cancel</button>
                                                </div>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if (($canManageItems || $canAddItems) && $isOpen): ?>
                        <details class="clarification-accordion" style="margin-top:14px;">
                            <summary class="btn-clarify-toggle">+ Add Item</summary>
                            <form method="post" class="clarify-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="add_item" value="1">
                                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                    <input type="text" name="item_name" placeholder="Item name *" required style="flex:2;">
                                    <input type="text" name="item_spec" placeholder="Specification" style="flex:2;">
                                    <input type="number" step="0.001" min="0" name="item_qty" placeholder="Qty" value="1" style="flex:1;">
                                    <input type="text" name="item_unit" placeholder="Unit" style="flex:1;">
                                    <input type="text" name="item_make" placeholder="Make" style="flex:1;">
                                    <input type="text" name="item_origin" placeholder="Origin" style="flex:1;">
                                </div>
                                <div style="margin-top:8px;">
                                    <button class="btn btn-primary btn-sm" type="submit">Add Item</button>
                                </div>
                            </form>
                        </details>
                        <?php endif; ?>
                    </div>

                    <!-- ── Supplier Quotes Tab ────────────────────── -->
                    <div id="tab-supplier-quotes" class="tab-pane">
                        <p class="text-muted" style="margin:0 0 10px;">
                            Record one or more supplier prices per product. The selected quote drives costing and the customer quotation.
                            The customer quotation is prepared only after an admin authorises the selling price.
                        </p>
                        <?php if ($quoteItemOptions): ?>
                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:10px;">
                                <div style="display:flex; gap:8px; align-items:center;">
                                    <label for="supplierQuoteFilter" class="text-muted" style="font-size:0.85rem; margin:0;">Filter product</label>
                                    <select id="supplierQuoteFilter" style="min-width:190px;">
                                        <option value="">All products</option>
                                        <?php foreach ($quoteItemOptions as $qo): ?>
                                            <option value="<?= (int)$qo['id'] ?>"><?= h($qo['item_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php if (can('supplier_quotes_manage') && $isOpen && $firstSupplierItemId): ?>
                                    <a id="addSupplierQuoteBtn" class="btn btn-sm btn-primary" data-base-url="<?= APP_URL ?>/supplier_quotes/record.php?return_to=inquiry&amp;inquiry_item_id=" data-default-item="<?= (int)$firstSupplierItemId ?>" href="<?= APP_URL ?>/supplier_quotes/record.php?return_to=inquiry&amp;inquiry_item_id=<?= (int)$firstSupplierItemId ?>" style="margin-left:auto;">Add Supplier Quote</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php
                        // Soft tints that read in both light and dark themes; one per supplier block.
                        $sqBlockTints = ['rgba(59,130,246,0.08)', 'rgba(245,158,11,0.10)', 'rgba(16,185,129,0.08)', 'rgba(100,116,139,0.14)', 'rgba(139,92,246,0.08)', 'rgba(244,63,94,0.07)'];
                        ?>
                        <style>
                            .sq-sheet td { vertical-align: top; }
                            .sq-sheet tbody.sq-block tr:first-child td { border-top: 2px solid var(--border, rgba(0,0,0,0.12)); }
                            .sq-sheet .sq-supplier strong { font-size: 0.95rem; }
                        </style>
                        <?php if ($status === 'Price Awaiting' && !empty($inquiry['price_requested_name'])): ?>
                            <div class="alert" style="margin-bottom:8px;">
                                <strong>Admin price requested by <?= h($inquiry['price_requested_name']) ?></strong><?= !empty($inquiry['price_requested_at']) ? ' on ' . h(date('d M Y H:i', strtotime($inquiry['price_requested_at']))) : '' ?>
                            </div>
                        <?php endif; ?>
                        <div class="table-container">
                            <table class="table sq-sheet">
                                <thead>
                                    <tr>
                                        <th>Company Name</th>
                                        <th>Product</th>
                                        <th class="text-right">Qty</th>
                                        <th>Unit</th>
                                        <th class="text-right">Unit Price</th>
                                        <th class="text-right">Total</th>
                                        <th>Note</th>
                                        <th>Technical Note</th>
                                        <th>Supplier File</th>
                                        <th>Admin Price</th>
                                        <th>Admin Message</th>
                                        <th>Admin File</th>
                                        <th class="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <?php if (!$supplierQuoteRows): ?>
                                <tbody>
                                    <tr>
                                        <td colspan="13" class="text-center empty-state">
                                            <?= (int)$supplierQuoteStats['products_total'] === 0
                                                ? 'No product lines on this inquiry yet.'
                                                : 'No supplier quotations recorded yet.' ?>
                                        </td>
                                    </tr>
                                </tbody>
                                <?php endif; ?>
                                <?php
                                // Long text: clamp to two lines, full text in the hover tooltip.
                                $sqClip = function (?string $text, string $class = ''): string {
                                    $text = trim((string)$text);
                                    if ($text === '') return '<span class="text-muted">&mdash;</span>';
                                    return '<span class="sq-clip ' . $class . '" data-tip="' . h($text) . '">' . h($text) . '</span>';
                                };
                                $sqFile = function (?string $path, string $kind, int $quoteId) use ($mysqli): string {
                                    $links = '';
                                    foreach (attachment_files($mysqli, $kind, $quoteId) as $sf) {
                                        $links .= '<a class="sq-file" style="display:block;" href="' . h($sf['url']) . '" data-tip="' . h($sf['name']) . '">&#128206; View</a>';
                                    }
                                    return $links !== '' ? $links : '<span class="text-muted">&mdash;</span>';
                                };
                                ?>
                                <?php $blockNo = 0; foreach ($supplierQuoteBlocks as $block):
                                    $tint = $sqBlockTints[$blockNo++ % count($sqBlockTints)];
                                ?>
                                <tbody class="sq-block" style="background:<?= $tint ?>;">
                                    <?php foreach ($block['rows'] as $rowNo => $sqRow):
                                        $quoteUnit = trim((string)($sqRow['quote_unit'] ?? ''));
                                        if ($quoteUnit === '') $quoteUnit = (string)($sqRow['item_unit'] ?? '');
                                        $quoteItemName = trim((string)($sqRow['quote_item_name'] ?? ''));
                                        $chosenQuote = $supplierQuoteGroups[(int)$sqRow['inquiry_item_id']]['chosen'] ?? null;
                                        $isAwarded = (int)$sqRow['is_awarded'] === 1;
                                        $lineTotal = (float)$sqRow['quantity'] * (float)$sqRow['quoted_price'];
                                    ?>
                                    <tr data-item-id="<?= (int)$sqRow['inquiry_item_id'] ?>"<?= $isAwarded ? ' class="sq-in-use"' : '' ?>>
                                        <td>
                                            <div class="sq-supplier"<?= $rowNo > 0 ? ' style="visibility:hidden;"' : '' ?>>
                                                <strong><?= h($block['name']) ?></strong>
                                            </div>
                                        </td>
                                        <td>
                                            <?= h($sqRow['item_name']) ?>
                                            <?php if ($quoteItemName !== '' && $quoteItemName !== (string)$sqRow['item_name']): ?>
                                                <small class="text-muted" style="display:block;"><?= h($quoteItemName) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right text-nowrap"><?= h(money((float)$sqRow['quantity'])) ?></td>
                                        <td><?= h($quoteUnit !== '' ? $quoteUnit : '-') ?></td>
                                        <td class="text-right text-nowrap"><?= h($sqRow['currency']) ?> <?= h(money((float)$sqRow['quoted_price'])) ?>
                                            <?php if (!empty($sqRow['quoted_by_name'])): ?>
                                                <small class="text-muted" style="display:block;" title="<?= !empty($sqRow['quoted_at']) ? h(date('d M Y H:i', strtotime($sqRow['quoted_at']))) : '' ?>">by <?= h($sqRow['quoted_by_name']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right text-nowrap"><strong><?= h($sqRow['currency']) ?> <?= h(money($lineTotal)) ?></strong></td>
                                        <td><?= $sqClip($sqRow['notes'] ?? '') ?></td>
                                        <td><?= $sqClip($sqRow['technical_compliance'] ?? '') ?></td>
                                        <td class="text-nowrap"><?= $sqFile($sqRow['attachment_path'] ?? '', 'supplier_quote', (int)$sqRow['quote_id']) ?></td>
                                        <td class="text-nowrap">
                                            <?php if ($sqRow['admin_price'] !== null): ?>
                                                <strong><?= h($sqRow['admin_price_currency'] ?: $inquiry['currency']) ?> <?= h(money((float)$sqRow['admin_price'])) ?></strong>
                                            <?php else: ?>
                                                <span class="text-muted">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $sqClip($sqRow['admin_message'] ?? '', 'sq-admin-msg') ?></td>
                                        <td class="text-nowrap"><?= $sqFile($sqRow['admin_attachment_path'] ?? '', 'supplier_quote_admin', (int)$sqRow['quote_id']) ?></td>
                                        <td class="text-right">
                                            <?php if (can('supplier_quotes_manage') && $isOpen): ?>
                                                <div class="sq-actions">
                                                    <?php if (is_admin()):
                                                        $usePayload = [
                                                            'id'         => (int)$sqRow['quote_id'],
                                                            'item_id'    => (int)$sqRow['inquiry_item_id'],
                                                            'title'      => $block['name'] . ' · ' . $sqRow['item_name'],
                                                            'supplier'   => $sqRow['currency'] . ' ' . money((float)$sqRow['quoted_price']) . ($quoteUnit !== '' ? ' / ' . $quoteUnit : ''),
                                                            'price'      => $sqRow['admin_price'] !== null ? rtrim(rtrim(number_format((float)$sqRow['admin_price'], 4, '.', ''), '0'), '.') : '',
                                                            'currency'   => ($sqRow['admin_price_currency'] ?? '') ?: $sqRow['currency'],
                                                            'message'    => (string)($sqRow['admin_message'] ?? ''),
                                                            'files'      => attachment_files($mysqli, 'supplier_quote_admin', (int)$sqRow['quote_id']),
                                                            'in_use'     => $isAwarded,
                                                        ];
                                                    ?>
                                                        <button class="btn btn-sm sq-icon <?= $isAwarded ? 'sq-icon-price' : 'sq-icon-use' ?> sq-use-btn" type="button" data-use="<?= h(json_encode($usePayload, JSON_UNESCAPED_UNICODE)) ?>" data-tip="<?= $isAwarded ? 'Update price' : 'Use this quote' ?>" aria-label="<?= $isAwarded ? 'Update price' : 'Use this quote' ?>"><?= $isAwarded ? '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.59 13.41 13.42 20.58a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>' : '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>' ?></button>
                                                    <?php elseif (!$isAwarded): ?>
                                                        <form method="post" style="display:inline;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="award_supplier_quote_id" value="<?= (int)$sqRow['quote_id'] ?>">
                                                            <input type="hidden" name="award_inquiry_item_id" value="<?= (int)$sqRow['inquiry_item_id'] ?>">
                                                            <button class="btn btn-sm sq-icon sq-icon-use" type="submit" data-tip="Use this quote" aria-label="Use this quote"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg></button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <?php if ($isAwarded): ?>
                                                        <form method="post" style="display:inline;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="award_supplier_quote_id" value="<?= (int)$sqRow['quote_id'] ?>">
                                                            <input type="hidden" name="award_inquiry_item_id" value="<?= (int)$sqRow['inquiry_item_id'] ?>">
                                                            <input type="hidden" name="award_action" value="clear">
                                                            <button class="btn btn-sm sq-icon sq-icon-clear" type="submit" data-tip="Clear selection" aria-label="Clear selection"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <?php
                                                        $editPayload = [
                                                            'id'         => (int)$sqRow['quote_id'],
                                                            'item_id'    => (int)$sqRow['inquiry_item_id'],
                                                            'supplier'   => (string)($sqRow['supplier_display_name'] ?? ''),
                                                            'price'      => rtrim(rtrim(number_format((float)$sqRow['quoted_price'], 4, '.', ''), '0'), '.'),
                                                            'qty'        => qty_input_value($sqRow['quantity']),
                                                            'unit'       => trim((string)($sqRow['quote_unit'] ?? '')),
                                                            'currency'   => (string)$sqRow['currency'],
                                                            'basis'      => strtoupper((string)($sqRow['price_basis'] ?? '')),
                                                            'notes'      => (string)($sqRow['notes'] ?? ''),
                                                            'technical'  => (string)($sqRow['technical_compliance'] ?? ''),
                                                            'files'      => attachment_files($mysqli, 'supplier_quote', (int)$sqRow['quote_id']),
                                                        ];
                                                    ?>
                                                    <button type="button" class="btn btn-sm sq-icon sq-icon-edit sq-edit-btn" data-quote="<?= h(json_encode($editPayload, JSON_UNESCAPED_UNICODE)) ?>" data-tip="Edit quotation" aria-label="Edit quotation"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg></button>
                                                    <form method="post" style="display:inline;" onsubmit="return confirm('Remove this supplier quotation?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="delete_supplier_quote_id" value="<?= (int)$sqRow['quote_id'] ?>">
                                                        <button class="btn btn-sm sq-icon sq-icon-del" type="submit" data-tip="Delete" aria-label="Delete"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg></button>
                                                    </form>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <?php endforeach; ?>
                                <tbody>
                                    <tr id="supplierQuoteFilterEmpty" style="display:none;">
                                        <td colspan="13" class="text-center empty-state">No supplier quotations for this product.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <script>
                        (function () {
                            var filter = document.getElementById('supplierQuoteFilter');
                            if (!filter) return;
                            var addBtn = document.getElementById('addSupplierQuoteBtn');
                            var rows = Array.prototype.slice.call(document.querySelectorAll('#tab-supplier-quotes tbody tr[data-item-id]'));
                            var empty = document.getElementById('supplierQuoteFilterEmpty');
                            var baseUrl = addBtn ? (addBtn.getAttribute('data-base-url') || '') : '';
                            var defaultItem = addBtn ? (addBtn.getAttribute('data-default-item') || '') : '';

                            function applyFilter() {
                                var itemId = filter.value;
                                var visible = 0;
                                rows.forEach(function (row) {
                                    var show = itemId === '' || row.getAttribute('data-item-id') === itemId;
                                    row.style.display = show ? '' : 'none';
                                    if (show) visible++;
                                });
                                if (empty) {
                                    empty.style.display = (itemId !== '' && rows.length > 0 && visible === 0) ? '' : 'none';
                                }
                                // Supplier name only on the first visible row of each block.
                                document.querySelectorAll('#tab-supplier-quotes tbody.sq-block').forEach(function (block) {
                                    var first = true;
                                    block.querySelectorAll('tr[data-item-id]').forEach(function (row) {
                                        var name = row.querySelector('.sq-supplier');
                                        var shown = row.style.display !== 'none';
                                        if (name) name.style.visibility = (shown && first) ? '' : 'hidden';
                                        if (shown) first = false;
                                    });
                                });
                                if (addBtn) {
                                    var target = itemId || defaultItem;
                                    if (target) {
                                        addBtn.setAttribute('href', baseUrl + encodeURIComponent(target));
                                    }
                                }
                            }

                            document.getElementById('tab-supplier-quotes').addEventListener('click', function (e) {
                                var t = e.target.closest('.sq-use-toggle');
                                if (!t) return;
                                var form = t.closest('td').querySelector('.sq-use-form');
                                if (form) form.hidden = !form.hidden;
                            });
                            filter.addEventListener('change', applyFilter);
                            applyFilter();
                        })();
                        </script>
                    </div>

                    <!-- ── Quotations Tab ─────────────────────────── -->
                    <div id="tab-quotes" class="tab-pane">
                        <?php if (can('quotes_manage') && $isOpen): ?>
                            <div style="display:flex; justify-content:flex-end; margin-bottom:10px;">
                                <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/quotations/create.php?inquiry_id=<?= $id ?>">+ Create Quotation</a>
                            </div>
                        <?php endif; ?>
                        <div class="table-container">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Quotation No.</th>
                                        <th>Revision</th>
                                        <th>Quote Date</th>
                                        <th>Valid Until</th>
                                        <th>Total</th>
                                        <th>Status</th>
                                        <th class="text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($quotations->num_rows === 0): ?>
                                        <tr><td colspan="7" class="text-center empty-state">No customer quotations yet.</td></tr>
                                    <?php endif; ?>
                                    <?php while ($q = $quotations->fetch_assoc()): ?>
                                    <tr>
                                        <td>
                                            <a href="<?= APP_URL ?>/quotations/view.php?id=<?= (int)$q['id'] ?>"><?= h($q['quotation_no']) ?></a>
                                            <?php if (!empty($q['attachment_path'])): ?>
                                                <span class="status-pill" style="margin-left:6px;">PDF</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>Rev <?= (int)$q['revision_no'] ?></td>
                                        <td><?= h($q['quote_date']) ?></td>
                                        <td><?= $q['validity_until'] ? h($q['validity_until']) : '-' ?></td>
                                        <td><?= h($q['currency']) ?> <?= h(money((float)$q['total_amount'])) ?></td>
                                        <td><span class="status-pill status-<?= h(strtolower($q['status'])) ?>"><?= h($q['status']) ?></span></td>
                                        <td class="text-right">
                                            <div class="sq-actions">
                                                <a class="sq-icon sq-icon-price" href="<?= APP_URL ?>/quotations/view.php?id=<?= (int)$q['id'] ?>" data-tip="Open / Dispatch" aria-label="Open"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></a>
                                                <?php if (can('quotes_manage') && in_array($q['status'], ['Draft', 'Sent'], true)): ?>
                                                    <?php if (empty($q['attachment_path'])): ?>
                                                        <a class="sq-icon sq-icon-edit" href="<?= APP_URL ?>/quotations/edit.php?id=<?= (int)$q['id'] ?>" data-tip="Edit quotation" aria-label="Edit"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg></a>
                                                    <?php endif; ?>
                                                    <form method="post" style="margin:0;" onsubmit="return confirm('Delete quotation <?= h($q['quotation_no']) ?>? This cannot be undone.');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="delete_quotation_id" value="<?= (int)$q['id'] ?>">
                                                        <button class="sq-icon sq-icon-del" type="submit" data-tip="Delete quotation" aria-label="Delete"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg></button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- ── Costing Tab ────────────────────────────── -->
                    <div id="tab-costing" class="tab-pane">
                        <?php if (!$costing): ?>
                            <p class="empty-state">No costing prepared for this inquiry yet.</p>
                        <?php else: ?>
                            <div class="grid-details">
                                <div class="detail-item"><span class="d-label">Unit Rate</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['unit_rate'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Duties & Taxes</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['duties_taxes'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Freight-Imp</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['freight_imp'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Freight-Loc</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['freight_loc'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Clrng Chrg</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['clrng_chrg'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Oth/Misc.</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['oth_misc'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Esc. Fact.</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['esc_fact'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">Total Cost (TC)</span><span class="d-val"><strong><?= h($costing['currency']) ?> <?= h(money((float)$costing['total_cost'])) ?></strong></span></div>
                                <div class="detail-item"><span class="d-label">OC/Unit Rate</span><span class="d-val"><?= number_format((float)$costing['oc_unit_rate_percent'], 2) ?>%</span></div>
                                <div class="detail-item"><span class="d-label">ROI</span><span class="d-val"><?= h($costing['currency']) ?> <?= h(money((float)$costing['roi'])) ?></span></div>
                                <div class="detail-item"><span class="d-label">ROI/TC</span><span class="d-val"><?= number_format((float)$costing['roi_tc_percent'], 2) ?>%</span></div>
                                <div class="detail-item"><span class="d-label">Factor</span><span class="d-val"><strong><?= number_format((float)$costing['factor'], 2) ?></strong></span></div>
                            </div>
                            <?php if ($costing['notes']): ?>
                                <div class="text-block" style="margin-top:10px;">
                                    <span class="d-label">Costing Notes</span>
                                    <div class="text-content"><?= nl2br(h($costing['notes'])) ?></div>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <!-- ── Messages Tab ───────────────────────────── -->
                    <div id="tab-notes" class="tab-pane">
                        <form method="post" enctype="multipart/form-data" class="add-note-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="add_note" value="1">
                            <div class="form-group">
                                <textarea name="note_text" required rows="3" placeholder="Write a message / follow-up note..."></textarea>
                            </div>
                            <div class="msg-attach">
                                <label class="msg-attach-btn" for="message_attachment" title="Attach files (optional)">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                                    Attach
                                </label>
                                <?= attachment_picker('message_attachment', INQUIRY_ATTACHMENT_ACCEPT, [], false, 'message_attachment') ?>
                            </div>
                            <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                                <div>
                                    <label style="font-size:0.82rem;">Follow-up date (optional)</label>
                                    <input type="date" name="follow_up_date">
                                </div>
                                <div class="text-right" style="margin-left:auto;">
                                    <button class="btn btn-primary btn-sm" type="submit">Send Message</button>
                                </div>
                            </div>
                        </form>

                        <div class="notes-timeline chat-thread">
                            <?php if ($notes->num_rows > 0): ?>
                                <?php while ($n = $notes->fetch_assoc()):
                                    $isClarification = str_starts_with($n['note'], '[CLARIFICATION REQUESTED]');
                                    $isMine = (int)$n['user_id'] === (int)$me['id'];
                                ?>
                                    <div class="chat-row <?= $isMine ? 'mine' : '' ?>">
                                        <div class="chat-meta">
                                            <span class="user-avatar-sm"><?= h(strtoupper(substr($n['author_name'], 0, 1))) ?></span>
                                            <strong class="chat-author"><?= h($n['author_name']) ?></strong>
                                            <span class="chat-role"><?= h(role_label($n['author_role'])) ?></span>
                                            <span class="note-date"><?= h(date('d M Y, H:i', strtotime($n['created_at']))) ?></span>
                                            <?php if ($n['follow_up_date']): ?>
                                                <span class="note-date">Follow-up: <?= h($n['follow_up_date']) ?>
                                                    <?php if (!$n['follow_up_done']): ?>
                                                        <form method="post" style="display:inline;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="follow_up_done" value="<?= (int)$n['id'] ?>">
                                                            <button class="btn btn-outline btn-sm" type="submit">Mark Done</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="status-pill status-completed">Done</span>
                                                    <?php endif; ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="chat-bubble <?= $isClarification ? 'chat-clarification' : '' ?>">
                                            <?= nl2br(h($n['note'])) ?>
                                            <?php $msgFiles = attachment_files($mysqli, 'message', (int)$n['id']); if ($msgFiles): ?>
                                                <div class="chat-attachments">
                                                    <?php foreach ($msgFiles as $mf): ?>
                                                        <a href="<?= h($mf['url']) ?>" class="attachment-pill"><?= h($mf['name']) ?></a>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <p class="empty-state">No messages yet for this inquiry.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- ── History Tab ────────────────────────────── -->
                    <div id="tab-history" class="tab-pane">
                        <div class="table-container">
                            <table class="table">
                                <thead>
                                    <tr><th>Date & Time</th><th>From</th><th>To</th><th>Changed By</th></tr>
                                </thead>
                                <tbody>
                                    <?php while ($h = $history->fetch_assoc()): ?>
                                        <tr>
                                            <td class="text-muted text-nowrap"><?= h(date('d M Y, H:i', strtotime($h['changed_at']))) ?></td>
                                            <td><span class="status-pill text-sm"><?= h($h['old_status'] ?: 'None') ?></span></td>
                                            <td><span class="status-pill text-sm"><?= h($h['new_status']) ?></span></td>
                                            <td><strong><?= h($h['name']) ?></strong></td>
                                        </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

<?php if (can('supplier_quotes_manage') && $isOpen && $supplierQuoteRows): ?>
<div class="sq-modal" id="sqEditModal" hidden role="dialog" aria-modal="true" aria-labelledby="sqEditTitle">
    <div class="sq-modal-backdrop" data-close></div>
    <div class="sq-modal-dialog">
        <form method="post" enctype="multipart/form-data" id="sqEditForm" data-action-base="<?= APP_URL ?>/supplier_quotes/record.php?inquiry_item_id=">
            <?= csrf_field() ?>
            <input type="hidden" name="save_quote" value="1">
            <input type="hidden" name="return_to" value="inquiry">
            <input type="hidden" name="edit_quote_id" id="sqEditId">

            <div class="sq-modal-head">
                <div>
                    <h3 id="sqEditTitle">Edit Supplier Quotation</h3>
                    <p class="text-muted" id="sqEditSubtitle"></p>
                </div>
                <button type="button" class="sq-modal-x" data-close aria-label="Close">&times;</button>
            </div>

            <div class="sq-modal-body">
                <div class="sq-section-title">Supplier &amp; Product</div>
                <div class="sq-grid">
                    <div class="field sq-span-2">
                        <label for="sqEditSupplier">Company Name (Supplier) <span class="req">*</span></label>
                        <input type="text" id="sqEditSupplier" name="supplier_name" maxlength="150" required>
                    </div>
                    <div class="field sq-span-2">
                        <label for="sqEditProduct">Product <span class="req">*</span></label>
                        <select id="sqEditProduct" name="inquiry_item_id" required>
                            <?php foreach ($quoteItemOptions as $opt):
                                $optLabel = trim((string)$opt['item_name']);
                                $optSpec = trim((string)($opt['specification'] ?? ''));
                                if ($optSpec !== '') $optLabel .= ' — ' . $optSpec;
                            ?>
                                <option value="<?= (int)$opt['id'] ?>"><?= h($optLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="sq-section-title">Pricing</div>
                <div class="sq-grid sq-grid-3">
                    <div class="field">
                        <label for="sqEditQty">Quantity <span class="req">*</span></label>
                        <input type="number" step="any" min="0" id="sqEditQty" name="quantity" required>
                    </div>
                    <div class="field">
                        <label for="sqEditPrice">Unit Price <span class="req">*</span></label>
                        <input type="text" inputmode="decimal" id="sqEditPrice" name="quoted_price" placeholder="0.00" required>
                    </div>
                    <div class="field">
                        <label for="sqEditCurrency">Currency <span class="req">*</span></label>
                        <select id="sqEditCurrency" name="currency" required>
                            <?php foreach (app_currencies() as $c): ?>
                                <option value="<?= h($c) ?>"><?= h($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="sqEditPriceBasis">Price Basis <span class="req">*</span></label>
                        <select id="sqEditPriceBasis" name="price_basis" required>
                            <?php foreach (['EXW', 'FOB', 'CIF'] as $basis): ?>
                                <option value="<?= h($basis) ?>"><?= h($basis) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="sqEditUnit">Unit</label>
                        <select id="sqEditUnit" name="unit">
                            <option value="">Select unit</option>
                            <?php foreach (supplier_unit_options() as $u): ?>
                                <option value="<?= h($u) ?>"><?= h($u) ?></option>
                            <?php endforeach; ?>
                            <option value="__other">Other</option>
                        </select>
                        <input type="text" id="sqEditUnitOther" name="unit_other" maxlength="30" placeholder="Type unit" hidden style="margin-top:8px;">
                    </div>
                </div>

                <div class="sq-section-title">Notes &amp; Documents</div>
                <div class="sq-grid">
                    <div class="field sq-span-2">
                        <label for="sqEditNotes">Note</label>
                        <textarea id="sqEditNotes" name="notes" rows="2" placeholder="Optional note about this quotation"></textarea>
                    </div>
                    <div class="field sq-span-2">
                        <label for="sqEditTech">Technical Note</label>
                        <textarea id="sqEditTech" name="technical_compliance" rows="2" placeholder="Technical compliance, standards, deviations, or remarks"></textarea>
                    </div>
                    <div class="field sq-span-2">
                        <label for="sqEditFile">Attachment</label>
                        <?= attachment_picker('attachment', '.pdf,.jpg,.jpeg,.png,.gif,.doc,.docx,.xls,.xlsx,.zip,.msg', [], false, 'sqEditFile') ?>
                        <small class="text-muted">Optional. Up to 5 files, max 10 MB each.</small>
                    </div>
                </div>
            </div>

            <div class="sq-modal-foot">
                <button type="button" class="btn btn-outline" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<style>
    .sq-modal { position:fixed; inset:0; z-index:1000; display:flex; align-items:center; justify-content:center; padding:16px; }
    .sq-modal[hidden] { display:none; }
    .sq-modal-backdrop { position:absolute; inset:0; background:rgba(15,23,42,0.55); backdrop-filter:blur(2px); animation:sqFade .15s ease-out; }
    .sq-modal-dialog { position:relative; width:100%; max-width:680px; max-height:calc(100vh - 32px); display:flex; flex-direction:column;
        background:var(--surface-card, #fff); border:1px solid var(--border, rgba(0,0,0,0.1)); border-radius:14px;
        box-shadow:0 24px 60px rgba(0,0,0,0.3); animation:sqPop .18s ease-out; }
    .sq-modal-dialog > form { display:flex; flex-direction:column; min-height:0; }
    .sq-modal-head { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:18px 22px 14px; border-bottom:1px solid var(--border, rgba(0,0,0,0.1)); }
    .sq-modal-head h3 { margin:0; font-size:1.15rem; }
    .sq-modal-head p { margin:4px 0 0; font-size:0.85rem; }
    .sq-modal-x { background:none; border:0; font-size:1.6rem; line-height:1; cursor:pointer; color:inherit; opacity:.6; padding:0 4px; }
    .sq-modal-x:hover { opacity:1; }
    .sq-modal-body { padding:6px 22px 18px; overflow-y:auto; }
    .sq-section-title { font-size:0.72rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; opacity:.6; margin:16px 0 8px; }
    .sq-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px 16px; }
    .sq-grid-3 { grid-template-columns:2fr 1fr 1.3fr; }
    .sq-grid .field { margin:0; }
    .sq-grid input, .sq-grid select, .sq-grid textarea { width:100%; }
    .sq-span-2 { grid-column:1 / -1; }
    .sq-file-row { margin-bottom:6px; font-size:0.9rem; }
    .sq-modal-foot { display:flex; justify-content:flex-end; gap:10px; padding:14px 22px; border-top:1px solid var(--border, rgba(0,0,0,0.1)); }
    body.sq-modal-open { overflow:hidden; }
    @keyframes sqFade { from { opacity:0; } }
    @keyframes sqPop { from { opacity:0; transform:translateY(12px) scale(.98); } }
    @media (max-width: 600px) {
        .sq-grid, .sq-grid-3 { grid-template-columns:1fr; }
        .sq-modal { padding:0; align-items:flex-end; }
        .sq-modal-dialog { max-height:92vh; border-radius:14px 14px 0 0; }
    }
</style>
<script>
(function () {
    var modal = document.getElementById('sqEditModal');
    if (!modal) return;
    var form = document.getElementById('sqEditForm');
    var unit = document.getElementById('sqEditUnit');
    var other = document.getElementById('sqEditUnitOther');
    var $ = function (id) { return document.getElementById(id); };

    function setOther(show) {
        other.hidden = !show;
        other.required = show;
    }
    function open(q) {
        form.reset();
        form.action = form.getAttribute('data-action-base') + q.item_id;
        $('sqEditId').value = q.id;
        $('sqEditSupplier').value = q.supplier;
        $('sqEditProduct').value = String(q.item_id);
        $('sqEditPrice').value = q.price;
        $('sqEditQty').value = q.qty;
        $('sqEditCurrency').value = q.currency;
        var basisField = $('sqEditPriceBasis');
        basisField.value = Array.prototype.some.call(basisField.options, function (o) { return o.value === q.basis; }) ? q.basis : 'EXW';
        $('sqEditNotes').value = q.notes;
        $('sqEditTech').value = q.technical;
        var match = Array.prototype.find.call(unit.options, function (o) {
            return o.value !== '' && o.value !== '__other' && o.value.toLowerCase() === q.unit.toLowerCase();
        });
        if (q.unit === '') { unit.value = ''; setOther(false); other.value = ''; }
        else if (match) { unit.value = match.value; setOther(false); other.value = ''; }
        else { unit.value = '__other'; setOther(true); other.value = q.unit; }
        window.mfSetExisting($('sqEditFile').closest('[data-mf]'), q.files);
        $('sqEditSubtitle').textContent = q.supplier;
        modal.hidden = false;
        document.body.classList.add('sq-modal-open');
        setTimeout(function () { $('sqEditPrice').focus(); $('sqEditPrice').select(); }, 50);
    }
    function close() {
        modal.hidden = true;
        document.body.classList.remove('sq-modal-open');
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sq-edit-btn');
        if (btn) { open(JSON.parse(btn.getAttribute('data-quote'))); return; }
        if (!modal.hidden && e.target.closest('#sqEditModal [data-close]')) close();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.hidden) close();
    });
    unit.addEventListener('change', function () {
        setOther(unit.value === '__other');
        if (unit.value === '__other') other.focus(); else other.value = '';
    });
    form.addEventListener('submit', function () {
        form.querySelector('button[type=submit]').disabled = true;
        form.querySelector('button[type=submit]').textContent = 'Saving…';
    });
})();
</script>
<?php endif; ?>

<?php if (can('supplier_quotes_manage') && $isOpen && is_admin() && $supplierQuoteRows): ?>
<div class="sq-modal" id="sqUseModal" hidden role="dialog" aria-modal="true" aria-labelledby="sqUseTitle">
    <div class="sq-modal-backdrop" data-close></div>
    <div class="sq-modal-dialog" style="max-width:520px;">
        <form method="post" enctype="multipart/form-data" id="sqUseForm">
            <?= csrf_field() ?>
            <input type="hidden" name="award_supplier_quote_id" id="sqUseId">
            <input type="hidden" name="award_inquiry_item_id" id="sqUseItem">

            <div class="sq-modal-head">
                <div>
                    <h3 id="sqUseTitle">Use Supplier Quotation</h3>
                    <p class="text-muted" id="sqUseSubtitle"></p>
                </div>
                <button type="button" class="sq-modal-x" data-close aria-label="Close">&times;</button>
            </div>

            <div class="sq-modal-body">
                <div class="sq-supplier-price">Supplier price: <strong id="sqUseSupplierPrice"></strong></div>

                <div class="sq-section-title">Selling Price</div>
                <div class="sq-grid" style="grid-template-columns:2fr 1fr;">
                    <div class="field">
                        <label for="sqUsePrice">Price</label>
                        <input type="number" step="any" min="0" id="sqUsePrice" name="use_admin_price" placeholder="0.00">
                    </div>
                    <div class="field">
                        <label for="sqUseCurrency">Currency</label>
                        <select id="sqUseCurrency" name="use_admin_currency">
                            <?php foreach (app_currencies() as $c): ?>
                                <option value="<?= h($c) ?>"><?= h($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="sq-section-title">Message &amp; File for Staff</div>
                <div class="sq-grid">
                    <div class="field sq-span-2">
                        <label for="sqUseMessage">Message</label>
                        <textarea id="sqUseMessage" name="use_admin_message" rows="3" placeholder="Instructions for staff about this product"></textarea>
                    </div>
                    <div class="field sq-span-2">
                        <label for="sqUseFile">Attachment</label>
                        <?= attachment_picker('use_admin_attachment', '.pdf,.jpg,.jpeg,.png,.gif,.doc,.docx,.xls,.xlsx,.zip,.msg', [], false, 'sqUseFile') ?>
                        <small class="text-muted">Optional. Up to 5 files, max 10 MB each.</small>
                    </div>
                </div>
            </div>

            <div class="sq-modal-foot">
                <button type="button" class="btn btn-outline" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary" id="sqUseSubmit">Confirm Use</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('sqUseModal');
    if (!modal) return;
    var form = document.getElementById('sqUseForm');
    var $ = function (id) { return document.getElementById(id); };
    function close() { modal.hidden = true; document.body.classList.remove('sq-modal-open'); }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.sq-use-btn');
        if (btn) {
            var q = JSON.parse(btn.getAttribute('data-use'));
            form.reset();
            $('sqUseId').value = q.id;
            $('sqUseItem').value = q.item_id;
            $('sqUseSubtitle').textContent = q.title;
            $('sqUseSupplierPrice').textContent = q.supplier;
            $('sqUsePrice').value = q.price;
            $('sqUseCurrency').value = q.currency;
            $('sqUseMessage').value = q.message;
            window.mfSetExisting($('sqUseFile').closest('[data-mf]'), q.files);
            $('sqUseTitle').textContent = q.in_use ? 'Update Admin Price' : 'Use Supplier Quotation';
            $('sqUseSubmit').textContent = q.in_use ? 'Save Changes' : 'Confirm Use';
            $('sqUseSubmit').disabled = false;
            modal.hidden = false;
            document.body.classList.add('sq-modal-open');
            setTimeout(function () { $('sqUsePrice').focus(); }, 50);
            return;
        }
        if (!modal.hidden && e.target.closest('#sqUseModal [data-close]')) close();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) close(); });
    form.addEventListener('submit', function () { $('sqUseSubmit').disabled = true; $('sqUseSubmit').textContent = 'Saving…'; });
})();
</script>
<?php endif; ?>
<style>
    .sq-sheet { font-size:0.88rem; border-collapse:collapse; border:1px solid #000; }
    .sq-sheet th, .sq-sheet td { border:1px solid #000; }
    .sq-sheet thead th { border-bottom:2px solid #000; }
    .sq-sheet tbody.sq-block tr:first-child td { border-top:2px solid #000; }
    .sq-sheet th { white-space:nowrap; font-size:0.75rem; text-transform:uppercase; letter-spacing:.03em; }
    .sq-sheet tr.sq-in-use td { box-shadow:inset 0 0 0 9999px rgba(16,185,129,0.10); }
    .sq-sheet tr.sq-in-use td:first-child { border-left:3px solid #10b981; }
    .sq-clip { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; max-width:180px; min-width:110px; cursor:help; word-break:break-word; }
    .sq-admin-msg { color:var(--red, #dc2626); }
    .sq-file { text-decoration:none; white-space:nowrap; }
    .sq-actions { display:flex; gap:4px; justify-content:flex-end; flex-wrap:nowrap; align-items:center; }
    .sq-actions form { margin:0; }
    .sq-icon { width:30px; height:30px; padding:0; display:inline-flex; align-items:center; justify-content:center; border-radius:7px;
        border:1px solid transparent; background:transparent; cursor:pointer; transition:background .15s, color .15s; }
    .sq-icon-use   { color:#059669; border-color:rgba(5,150,105,.35); }
    .sq-icon-use:hover   { background:#059669; color:#fff; }
    .sq-icon-price { color:#2563eb; border-color:rgba(37,99,235,.35); }
    .sq-icon-price:hover { background:#2563eb; color:#fff; }
    .sq-icon-clear { color:#d97706; border-color:rgba(217,119,6,.35); }
    .sq-icon-clear:hover { background:#d97706; color:#fff; }
    .sq-icon-edit  { color:#475569; border-color:rgba(71,85,105,.35); }
    .sq-icon-edit:hover  { background:#475569; color:#fff; }
    .sq-icon-del   { color:#dc2626; border-color:rgba(220,38,38,.35); }
    .sq-icon-del:hover   { background:#dc2626; color:#fff; }
    .sq-supplier-price { padding:10px 12px; border-radius:8px; background:rgba(59,130,246,0.08); font-size:0.9rem; margin-top:12px; }
    .sq-tip { position:fixed; z-index:2000; max-width:360px; padding:8px 11px; border-radius:8px; font-size:0.85rem; line-height:1.45;
        background:#0f172a; color:#f8fafc; box-shadow:0 8px 24px rgba(0,0,0,0.25); white-space:pre-wrap; word-break:break-word; pointer-events:none; }
</style>
<script>
// Hover tooltip with the full text for clipped cells.
(function () {
    var tip = null;
    function hide() { if (tip) { tip.remove(); tip = null; } }
    document.addEventListener('mouseover', function (e) {
        var el = e.target.closest('[data-tip]');
        if (!el) return;
        hide();
        tip = document.createElement('div');
        tip.className = 'sq-tip';
        tip.textContent = el.getAttribute('data-tip');
        document.body.appendChild(tip);
        var r = el.getBoundingClientRect(), t = tip.getBoundingClientRect();
        var left = Math.min(Math.max(8, r.left), window.innerWidth - t.width - 8);
        var top = r.bottom + 6;
        if (top + t.height > window.innerHeight - 8) top = r.top - t.height - 6;
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
    });
    document.addEventListener('mouseout', function (e) {
        if (e.target.closest('[data-tip]')) hide();
    });
    window.addEventListener('scroll', hide, true);
})();
</script>
<div class="qp-modal" id="quotePopup" hidden role="dialog" aria-modal="true" aria-labelledby="quotePopupTitle">
    <div class="qp-backdrop" data-qp-close></div>
    <div class="qp-dialog">
        <div class="qp-head">
            <h3 id="quotePopupTitle">Quotation</h3>
            <button type="button" class="qp-x" data-qp-close aria-label="Close">&times;</button>
        </div>
        <div class="qp-body"><div class="qp-loading">Loading…</div><iframe id="quotePopupFrame" title="Quotation form"></iframe></div>
    </div>
</div>
<style>
    .qp-modal { position:fixed; inset:0; z-index:1500; display:flex; align-items:center; justify-content:center; padding:16px; }
    .qp-modal[hidden] { display:none; }
    .qp-backdrop { position:absolute; inset:0; background:rgba(15,23,42,0.55); backdrop-filter:blur(2px); }
    .qp-dialog { position:relative; width:100%; max-width:1280px; height:calc(100vh - 32px); display:flex; flex-direction:column;
        background:var(--surface-card, #fff); border:1px solid var(--border, rgba(0,0,0,0.1)); border-radius:14px; box-shadow:0 24px 60px rgba(0,0,0,0.3); overflow:hidden; }
    .qp-head { display:flex; justify-content:space-between; align-items:center; padding:14px 22px; border-bottom:1px solid var(--border, rgba(0,0,0,0.1)); }
    .qp-head h3 { margin:0; font-size:1.15rem; }
    .qp-x { background:none; border:0; font-size:1.6rem; line-height:1; cursor:pointer; color:inherit; opacity:.6; }
    .qp-x:hover { opacity:1; }
    .qp-body { position:relative; flex:1; min-height:0; background:var(--bg-body, #f8fafc); }
    .qp-body iframe { position:absolute; inset:0; width:100%; height:100%; border:0; }
    .qp-loading { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; opacity:.6; }
    a.sq-icon { text-decoration:none; }
    @media (max-width: 600px) { .qp-modal { padding:0; } .qp-dialog { height:100vh; border-radius:0; } }
</style>
<script>
// Create / edit quotation open in a popup; the inquiry page stays open.
(function () {
    var modal = document.getElementById('quotePopup');
    var frame = document.getElementById('quotePopupFrame');
    function close() { modal.hidden = true; frame.src = 'about:blank'; document.body.classList.remove('sq-modal-open'); }
    document.addEventListener('click', function (e) {
        if (!modal.hidden && e.target.closest('[data-qp-close]')) { close(); return; }
        var link = e.target.closest('a[href*="/quotations/create.php"], a[href*="/quotations/edit.php"]');
        if (!link || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        document.querySelectorAll('details.more-actions[open]').forEach(function (d) { d.removeAttribute('open'); });
        var url = link.href + (link.href.indexOf('?') >= 0 ? '&' : '?') + 'embed=1';
        document.getElementById('quotePopupTitle').textContent = link.href.indexOf('/edit.php') >= 0 ? 'Edit Quotation' : 'Create Quotation';
        frame.src = url;
        modal.hidden = false;
        document.body.classList.add('sq-modal-open');
    });
    window.addEventListener('message', function (e) {
        if (e.origin === window.location.origin && e.data === 'close-quote-popup') close();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) close(); });
})();
</script>
<style>
    .inquiry-summary-line { display:flex; gap:18px; flex-wrap:wrap; align-items:center; margin-top:6px; font-size:0.9rem; }
    .next-step-btn { font-size:1rem; padding:10px 22px; }
    .more-actions { position:relative; }
    .more-actions > summary { list-style:none; cursor:pointer; }
    .more-actions > summary::-webkit-details-marker { display:none; }
    .more-actions-panel { position:absolute; right:0; top:calc(100% + 6px); z-index:50; width:300px; max-height:70vh; overflow:auto;
        background:var(--surface-card); border:1px solid var(--border); border-radius:10px; padding:12px; box-shadow:0 10px 30px rgba(0,0,0,0.15); }
    @media (max-width: 600px) { .more-actions-panel { position:fixed; left:16px; right:16px; width:auto; top:120px; } }
</style>

<script>
// Close "More" when clicking elsewhere.
document.addEventListener('click', function (e) {
    document.querySelectorAll('details.more-actions[open]').forEach(function (d) {
        if (!d.contains(e.target)) d.removeAttribute('open');
    });
});
function switchTab(evt, tabId) {
    let i, tabcontent, tablinks;
    tabcontent = document.getElementsByClassName("tab-pane");
    for (i = 0; i < tabcontent.length; i++) tabcontent[i].classList.remove("active");
    tablinks = document.getElementsByClassName("tab-btn");
    for (i = 0; i < tablinks.length; i++) tablinks[i].classList.remove("active");
    document.getElementById(tabId).classList.add("active");
    evt.currentTarget.classList.add("active");
}
function openHashTab() {
    var map = {'#notes':'tab-notes','#tab-notes':'tab-notes','#items':'tab-items','#tab-items':'tab-items',
        '#supplier-quotes':'tab-supplier-quotes','#tab-supplier-quotes':'tab-supplier-quotes',
        '#quotes':'tab-quotes','#tab-quotes':'tab-quotes'};
    var tab = map[window.location.hash];
    if (tab) {
        var btn = document.querySelector("button[onclick*='" + tab + "']");
        if (btn) btn.click();
    }
}
window.addEventListener('hashchange', openHashTab);
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', openHashTab);
else openHashTab();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
<?php
$pageTitle = 'New Revision';
require_once __DIR__ . '/../includes/header.php';
require_can('quotes_manage');

$me = current_user();
$id = (int)($_POST['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_URL . '/quotations/view.php?id=' . $id);
    exit;
}
verify_csrf();

$stmt = $mysqli->prepare("SELECT * FROM customer_quotations WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$q = $stmt->get_result()->fetch_assoc();
if (!$q) { not_found('Quotation'); }

// Staff may only revise a quotation that belongs to one of their own inquiries.
if (!can('inquiry_view_all') && (int)($q['inquiry_id'] ?? 0) > 0
    && !user_can_access_inquiry($mysqli, (int)$me['id'], (int)$q['inquiry_id'])) {
    http_response_code(403);
    die('You do not have access to this quotation.');
}

// Next revision number for this inquiry
$revStmt = $mysqli->prepare("SELECT COALESCE(MAX(revision_no),0) + 1 AS next_rev FROM customer_quotations WHERE inquiry_id = ?");
$revStmt->bind_param('i', $q['inquiry_id']);
$revStmt->execute();
$nextRev = (int)$revStmt->get_result()->fetch_assoc()['next_rev'];

$quotationNo = generate_ref($mysqli, 'customer_quotations', 'quotation_no', 'QT');

$ins = $mysqli->prepare("INSERT INTO customer_quotations
    (inquiry_id, customer_id, quotation_no, revision_no, quote_date, validity_until,
     delivery_terms, payment_terms, currency, total_amount, status, created_by)
    VALUES (?,?,?,?,?,?,?,?,?,?, 'Draft', ?)");
$quoteDate = date('Y-m-d');
$ins->bind_param(
    'iisisssssdi',
    $q['inquiry_id'], $q['customer_id'], $quotationNo, $nextRev, $quoteDate,
    $q['validity_until'], $q['delivery_terms'], $q['payment_terms'], $q['currency'],
    $q['total_amount'], $me['id']
);
$ins->execute();
$newId = (int)$mysqli->insert_id;

$itemStmt = $mysqli->prepare("SELECT item_name, specification, quantity, unit, make, origin, unit_price, amount,
                                     inquiry_item_id, supplier_quotation_id, cost_price, cost_currency, cost_basis,
                                     margin_amount, margin_percent
                              FROM quotation_items WHERE quotation_id = ? ORDER BY id ASC");
$itemStmt->bind_param('i', $id);
$itemStmt->execute();
$oldItems = $itemStmt->get_result();

/*
 * The new revision copies provenance and cost along with the prices, so a
 * revised quotation can still answer "what did we pay vs what did we sell".
 * Inline SQL, not bind_param: nullable numbers must stay NULL, not become 0.
 */
$esc = fn(string $v): string => $mysqli->real_escape_string($v);
$copyRows = [];
while ($li = $oldItems->fetch_assoc()) {
    $itemRef = !empty($li['inquiry_item_id']) ? (int)$li['inquiry_item_id'] : null;
    $quoteId = !empty($li['supplier_quotation_id']) ? (int)$li['supplier_quotation_id'] : null;
    $costPrice = ($li['cost_price'] === null || $li['cost_price'] === '') ? null : (float)$li['cost_price'];
    $costCur   = !empty($li['cost_currency']) ? strtoupper((string)$li['cost_currency']) : null;
    $costBasis = !empty($li['cost_basis']) ? strtoupper((string)$li['cost_basis']) : null;
    $marginAmt = ($li['margin_amount'] === null || $li['margin_amount'] === '') ? null : (float)$li['margin_amount'];
    $marginPct = ($li['margin_percent'] === null || $li['margin_percent'] === '') ? null : (float)$li['margin_percent'];

    $copyRows[] = "("
        . (int)$newId . ", "
        . "'" . $esc($li['item_name']) . "', "
        . "'" . $esc((string)($li['specification'] ?? '')) . "', "
        . (float)$li['quantity'] . ", "
        . "'" . $esc((string)($li['unit'] ?? '')) . "', "
        . "'" . $esc((string)($li['make'] ?? '')) . "', "
        . "'" . $esc((string)($li['origin'] ?? '')) . "', "
        . number_format((float)$li['unit_price'], 2, '.', '') . ", "
        . number_format((float)$li['amount'], 2, '.', '') . ", "
        . ($itemRef === null ? 'NULL' : (int)$itemRef) . ", "
        . ($quoteId === null ? 'NULL' : (int)$quoteId) . ", "
        . ($costPrice === null ? 'NULL' : number_format($costPrice, 2, '.', '')) . ", "
        . ($costCur === null ? 'NULL' : "'" . $esc($costCur) . "'") . ", "
        . ($costBasis === null ? 'NULL' : "'" . $esc($costBasis) . "'") . ", "
        . ($marginAmt === null ? 'NULL' : number_format($marginAmt, 2, '.', '')) . ", "
        . ($marginPct === null ? 'NULL' : number_format($marginPct, 4, '.', '')) . ")";
}
if ($copyRows) {
    $copySql = "INSERT INTO quotation_items
        (quotation_id, item_name, specification, quantity, unit, make, origin, unit_price, amount,
         inquiry_item_id, supplier_quotation_id, cost_price, cost_currency, cost_basis,
         margin_amount, margin_percent)
        VALUES " . implode(', ', $copyRows);
    $mysqli->query($copySql);
}

flash_set('New revision created. Adjust prices and terms below, then save.');
header('Location: ' . APP_URL . '/quotations/edit.php?id=' . $newId);
exit;
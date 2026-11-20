<?php
$pageTitle = 'Edit Quotation';
require_once __DIR__ . '/../includes/header.php';
require_can('quotes_manage');

$me = current_user();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$canSeeCustomer = can('customer_identity');

$stmt = $mysqli->prepare("SELECT q.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, c.name AS customer_name
                          FROM customer_quotations q
                          LEFT JOIN inquiries i ON i.id = q.inquiry_id
                          LEFT JOIN customers c ON c.id = q.customer_id
                          WHERE q.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$q = $stmt->get_result()->fetch_assoc();
if (!$q) { not_found('Quotation'); }

// Staff may only open a quotation that belongs to one of their own inquiries.
if (!can('inquiry_view_all') && (int)($q['inquiry_id'] ?? 0) > 0
    && !user_can_access_inquiry($mysqli, (int)$me['id'], (int)$q['inquiry_id'])) {
    http_response_code(403);
    die('You do not have access to this quotation.');
}

if (!in_array($q['status'], ['Draft', 'Sent'], true)) {
    flash_set('A dispatched quotation can no longer be edited.', 'error');
    embed_redirect(APP_URL . '/quotations/view.php?id=' . $id);
}

$errors = [];

// Existing line items (id => row). Edits are applied in place so the
// supplier provenance + cost survive - the old delete-then-reinsert wiped
// every cost/margin column the moment a draft was saved again.
$existingStmt = $mysqli->prepare("SELECT * FROM quotation_items WHERE quotation_id = ? ORDER BY id ASC");
$existingStmt->bind_param('i', $id);
$existingStmt->execute();
$existingItems = [];
foreach ($existingStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $existingItems[(int)$row['id']] = $row;
}

// Supplier costs for lines that are newly added while editing.
$supplierQuotes = !empty($q['inquiry_id']) ? inquiry_supplier_quotes($mysqli, (int)$q['inquiry_id']) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $quoteDate     = $_POST['quote_date'] ?? '';
    $validityUntil = trim($_POST['validity_until'] ?? '');
    $deliveryTerms = trim($_POST['delivery_terms'] ?? '');
    $paymentTerms  = trim($_POST['payment_terms'] ?? '');
    $currency      = trim($_POST['currency'] ?? '');

    if (!$quoteDate) $errors[] = 'Quote date is required.';
    if ($currency === '') $currency = $q['currency'];
    if (!is_app_currency($currency)) {
        $errors[] = 'Unsupported currency "' . $currency . '". Supported: ' . implode(', ', app_currencies()) . '.';
    }

    $lineItems = [];
    foreach ($_POST['items'] ?? [] as $li) {
        $itemName = trim($li['item_name'] ?? '');
        $qty      = $li['quantity'] ?? '';
        $price    = $li['unit_price'] ?? '';
        $spec     = trim($li['specification'] ?? '');
        $unit     = trim($li['unit'] ?? '');
        $make     = trim($li['make'] ?? '');
        $origin   = trim($li['origin'] ?? '');

        $emptyRow = ($itemName === '' && $spec === '' && $unit === '' && $make === '' && $origin === ''
                     && ($qty === '' || $qty === null) && ($price === '' || $price === null));
        if ($emptyRow) continue; // unused manual row

        if ($itemName === '') $errors[] = 'Item name is required for every line item.';
        if ($price !== '' && $price !== null && (!is_numeric($price) || (float)$price < 0)) {
            $errors[] = 'Unit price for "' . $itemName . '" must be zero or a positive number.';
        }
        $lineItems[] = [
            'item_id'         => isset($li['item_id']) && (int)$li['item_id'] > 0 ? (int)$li['item_id'] : null,
            'inquiry_item_id' => isset($li['inquiry_item_id']) && (int)$li['inquiry_item_id'] > 0 ? (int)$li['inquiry_item_id'] : null,
            'item_name'       => $itemName,
            'specification'   => $spec,
            'quantity'        => ($qty === '' || $qty === null) ? 1 : (float)$qty,
            'unit'            => $unit,
            'make'            => $make,
            'origin'          => $origin,
            'unit_price'      => ($price === '' || $price === null) ? 0 : (float)$price,
        ];
    }

    if (empty($lineItems)) $errors[] = 'Add at least one line item to the quotation.';

    if (empty($errors)) {
        $totalAmount = 0;
        foreach ($lineItems as $i => $li) {
            $li['amount'] = round($li['quantity'] * $li['unit_price'], 2);
            $totalAmount += $li['amount'];
            $lineItems[$i] = $li;
        }
        $totalAmount = round($totalAmount, 2);

        $validityUntil = $validityUntil !== '' ? $validityUntil : null;
        $esc = fn(string $v): string => $mysqli->real_escape_string($v);

        $headerSql = "UPDATE customer_quotations SET "
            . "quote_date='" . $esc($quoteDate) . "', "
            . "validity_until=" . ($validityUntil === null ? 'NULL' : "'" . $esc($validityUntil) . "'") . ", "
            . "delivery_terms='" . $esc($deliveryTerms) . "', "
            . "payment_terms='" . $esc($paymentTerms) . "', "
            . "currency='" . $esc($currency) . "', "
            . "total_amount=" . number_format($totalAmount, 2, '.', '') . " "
            . "WHERE id=" . (int)$id;

        // Rows mutate in place (UPDATE) or get appended (INSERT); removed
        // rows are deleted at the end. Cost/provenance is server data and is
        // never read back from the form.
        $rowStatements = [];
        $keptIds = [];
        foreach ($lineItems as $li) {
            $itemId = $li['item_id'];
            $existing = ($itemId !== null && isset($existingItems[$itemId])) ? $existingItems[$itemId] : null;

            $costPrice = null; $costCur = null; $costBasis = null; $quoteId = null; $itemRef = null;
            if ($existing) {
                $costPrice = $existing['cost_price'];
                $costCur   = $existing['cost_currency'];
                $costBasis = $existing['cost_basis'];
                $quoteId   = $existing['supplier_quotation_id'];
                $itemRef   = $existing['inquiry_item_id'];
            } elseif ($li['inquiry_item_id'] !== null && isset($supplierQuotes[$li['inquiry_item_id']]['chosen'])) {
                $chosen = $supplierQuotes[$li['inquiry_item_id']]['chosen'];
                $costPrice = (float)$chosen['quoted_price'];
                $costCur   = strtoupper((string)$chosen['currency']);
                $costBasis = strtoupper((string)$chosen['price_basis']);
                $quoteId   = (int)$chosen['id'];
                $itemRef   = $li['inquiry_item_id'];
            }

            // Margin is only recomputed when cost and sale share a currency;
            // otherwise the number would be a fiction.
            $marginAmt = null; $marginPct = null;
            if ($costPrice !== null && $costPrice !== '' && strtoupper((string)$costCur) === strtoupper((string)$currency)) {
                $marginAmt = round($li['unit_price'] - (float)$costPrice, 2);
                if ((float)$li['unit_price'] > 0) $marginPct = round(($marginAmt / (float)$li['unit_price']) * 100, 2);
            }

            if ($existing) {
                $keptIds[] = (int)$itemId;
                $rowStatements[] = "UPDATE quotation_items SET "
                    . "item_name='" . $esc($li['item_name']) . "', "
                    . "specification='" . $esc($li['specification']) . "', "
                    . "quantity=" . (float)$li['quantity'] . ", "
                    . "unit='" . $esc((string)$li['unit']) . "', "
                    . "make='" . $esc((string)$li['make']) . "', "
                    . "origin='" . $esc((string)$li['origin']) . "', "
                    . "unit_price=" . (float)$li['unit_price'] . ", "
                    . "amount=" . number_format((float)$li['amount'], 2, '.', '') . ", "
                    . "margin_amount=" . ($marginAmt === null ? 'NULL' : number_format((float)$marginAmt, 2, '.', '')) . ", "
                    . "margin_percent=" . ($marginPct === null ? 'NULL' : number_format((float)$marginPct, 4, '.', '')) . " "
                    . "WHERE id=" . (int)$itemId;
            } else {
                $rowStatements[] = "INSERT INTO quotation_items
                    (quotation_id, item_name, specification, quantity, unit, make, origin, unit_price, amount,
                     inquiry_item_id, supplier_quotation_id, cost_price, cost_currency, cost_basis,
                     margin_amount, margin_percent)
                    VALUES ("
                    . (int)$id . ", "
                    . "'" . $esc($li['item_name']) . "', "
                    . "'" . $esc($li['specification']) . "', "
                    . (float)$li['quantity'] . ", "
                    . "'" . $esc((string)$li['unit']) . "', "
                    . "'" . $esc((string)$li['make']) . "', "
                    . "'" . $esc((string)$li['origin']) . "', "
                    . number_format((float)$li['unit_price'], 2, '.', '') . ", "
                    . number_format((float)$li['amount'], 2, '.', '') . ", "
                    . ($itemRef === null ? 'NULL' : (int)$itemRef) . ", "
                    . ($quoteId === null ? 'NULL' : (int)$quoteId) . ", "
                    . ($costPrice === null || $costPrice === '' ? 'NULL' : number_format((float)$costPrice, 2, '.', '')) . ", "
                    . (empty($costCur) ? 'NULL' : "'" . $esc($costCur) . "'") . ", "
                    . (empty($costBasis) ? 'NULL' : "'" . $esc($costBasis) . "'") . ", "
                    . ($marginAmt === null ? 'NULL' : number_format((float)$marginAmt, 2, '.', '')) . ", "
                    . ($marginPct === null ? 'NULL' : number_format((float)$marginPct, 4, '.', '')) . ")";
            }
        }

        if ($keptIds) {
            $inList = implode(',', array_map('intval', $keptIds));
            $rowStatements[] = "DELETE FROM quotation_items WHERE quotation_id = " . (int)$id . " AND id NOT IN (" . $inList . ")";
        }

        $mysqli->begin_transaction();
        $ok = $mysqli->query($headerSql);
        foreach ($rowStatements as $sql) {
            if (!$ok) break;
            $ok = $mysqli->query($sql);
        }
        if (!$ok) {
            $mysqli->rollback();
            $errors[] = 'Could not save the changes: ' . $mysqli->error;
        } else {
            $mysqli->commit();
        }
    }

    if (empty($errors)) {
        flash_set('Quotation updated.');
        embed_redirect(is_embed() && (int)($q['inquiry_id'] ?? 0) > 0
            ? APP_URL . '/inquiries/view.php?id=' . (int)$q['inquiry_id'] . '#quotes'
            : APP_URL . '/quotations/view.php?id=' . $id);
    }
} else {
    $lineItems = array_values($existingItems);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit Quotation</h1>
        <p class="page-subtitle"><?= h($q['quotation_no']) ?> — <?= h($q['system_ref_no'] ?: '') ?></p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/quotations/view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to Quotation
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post">
    <?php if (is_embed()): ?><input type="hidden" name="embed" value="1"><?php endif; ?>
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            Quotation Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Inquiry</label>
                <input type="text" value="<?= h($q['system_ref_no'] . ' — ' . $q['inquiry_title']) ?>" readonly>
            </div>
            <?php if ($canSeeCustomer): ?>
            <div class="field">
                <label>Customer</label>
                <input type="text" value="<?= h($q['customer_name'] ?: '-') ?>" readonly>
            </div>
            <?php endif; ?>
            <div class="field">
                <label>Quote Date <span class="req">*</span></label>
                <input type="date" name="quote_date" value="<?= h($_POST['quote_date'] ?? $q['quote_date']) ?>" required>
            </div>
            <div class="field">
                <label>Valid Until</label>
                <input type="date" name="validity_until" value="<?= h($_POST['validity_until'] ?? $q['validity_until']) ?>">
            </div>
            <div class="field">
                <label>Currency</label>
                <select name="currency">
                    <?php foreach (['USD','EUR','GBP','PKR','AED','SAR','CNY'] as $cur): ?>
                        <option value="<?= $cur ?>" <?= ($_POST['currency'] ?? $q['currency']) === $cur ? 'selected' : '' ?>><?= $cur ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Delivery Terms</label>
                <input type="text" name="delivery_terms" value="<?= h($_POST['delivery_terms'] ?? $q['delivery_terms']) ?>">
            </div>
            <div class="field">
                <label>Payment Terms</label>
                <input type="text" name="payment_terms" value="<?= h($_POST['payment_terms'] ?? $q['payment_terms']) ?>">
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
            Line Items
        </h2>

        <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr>
                    <th style="width:24px">#</th>
                    <th>Item Name <span class="req">*</span></th>
                    <th>Specification</th>
                    <th style="width:90px">Qty</th>
                    <th style="width:80px">Unit</th>
                    <th style="width:120px">Make</th>
                    <th style="width:110px">Origin</th>
                    <th style="width:110px">Unit Price</th>
                    <th style="width:80px"></th>
                </tr>
            </thead>
            <tbody id="quoteItems">
                <?php $rowNo = 0; foreach ($lineItems as $li): $rowNo++; ?>
                    <tr class="quote-item-row">
                        <td class="text-muted"><?= $rowNo ?></td>
                        <td>
                            <input type="text" name="items[<?= $rowNo - 1 ?>][item_name]" value="<?= h($li['item_name'] ?? '') ?>" required>
                            <input type="hidden" name="items[<?= $rowNo - 1 ?>][item_id]" value="<?= (int)($li['item_id'] ?? $li['id'] ?? 0) ?>">
                            <input type="hidden" name="items[<?= $rowNo - 1 ?>][inquiry_item_id]" value="<?= (int)($li['inquiry_item_id'] ?? 0) ?>">
                        </td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][specification]" value="<?= h($li['specification'] ?? '') ?>"></td>
                        <td><input type="number" name="items[<?= $rowNo - 1 ?>][quantity]" value="<?= h($li['quantity'] ?? '') ?>" step="0.001" min="0"></td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][unit]" value="<?= h($li['unit'] ?? '') ?>"></td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][make]" value="<?= h($li['make'] ?? '') ?>"></td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][origin]" value="<?= h($li['origin'] ?? '') ?>"></td>
                        <td><input type="number" name="items[<?= $rowNo - 1 ?>][unit_price]" value="<?= h($li['unit_price'] ?? '') ?>" step="0.01" min="0"></td>
                        <td><button type="button" class="btn btn-outline btn-sm" onclick="removeItemRow(this)">Remove</button></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <button type="button" class="btn btn-outline btn-sm" onclick="addItemRow()">+ Add Row</button>
    </div>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit">Save Changes</button>
        <?php if (is_embed()): ?>
            <button type="button" class="btn btn-outline" onclick="window.top.postMessage('close-quote-popup', '*')">Cancel</button>
        <?php else: ?>
            <a class="btn btn-outline" href="<?= APP_URL ?>/quotations/view.php?id=<?= $id ?>">Cancel</a>
        <?php endif; ?>
    </div>
</form>

<script>
function addItemRow() {
    const tbody = document.getElementById('quoteItems');
    const tr = document.createElement('tr');
    tr.className = 'quote-item-row';
    const n = tbody.getElementsByTagName('tr').length + 1;
    const i = n - 1;
    tr.innerHTML =
        '<td class="text-muted">' + n + '</td>' +
        '<td><input type="text" name="items[' + i + '][item_name]" required>' +
        '<input type="hidden" name="items[' + i + '][item_id]" value="0">' +
        '<input type="hidden" name="items[' + i + '][inquiry_item_id]" value="0"></td>' +
        '<td><input type="text" name="items[' + i + '][specification]"></td>' +
        '<td><input type="number" name="items[' + i + '][quantity]" step="0.001" min="0"></td>' +
        '<td><input type="text" name="items[' + i + '][unit]"></td>' +
        '<td><input type="text" name="items[' + i + '][make]"></td>' +
        '<td><input type="text" name="items[' + i + '][origin]"></td>' +
        '<td><input type="number" name="items[' + i + '][unit_price]" step="0.01" min="0"></td>' +
        '<td><button type="button" class="btn btn-outline btn-sm" onclick="removeItemRow(this)">Remove</button></td>';
    tbody.appendChild(tr);
}
function removeItemRow(btn) {
    const tbody = document.getElementById('quoteItems');
    if (tbody.getElementsByTagName('tr').length > 1) {
        btn.closest('tr').remove();
        reindexRows();
    }
}
function reindexRows() {
    document.querySelectorAll('#quoteItems tr').forEach(function (tr, idx) {
        tr.cells[0].textContent = idx + 1;
        tr.querySelectorAll('input').forEach(function (inp) {
            inp.name = inp.name.replace(/^items\[\d*\]/, 'items[' + idx + ']');
        });
    });
}
document.addEventListener('DOMContentLoaded', reindexRows);
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
<?php
$pageTitle = 'New Quotation';
require_once __DIR__ . '/../includes/header.php';
require_can('quotes_manage');

$me = current_user();
$errors = [];
$warnings = [];

// Two ways to produce the customer offer: build it line by line in the
// system, or upload the quotation PDF the customer will actually receive.
$quoteMode = ($_POST['quote_mode'] ?? $_GET['mode'] ?? 'manual') === 'pdf' ? 'pdf' : 'manual';

// Eligible inquiries (a quotation cannot be produced for a closed inquiry)
$scopeWhere = inquiry_scope($mysqli);
$inqListStmt = $mysqli->query("SELECT i.id, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.status
                               FROM inquiries i
                               WHERE i.status NOT IN ('Completed','Cancelled') AND ($scopeWhere)
                               ORDER BY i.created_at DESC");
$inqList = $inqListStmt ? $inqListStmt->fetch_all(MYSQLI_ASSOC) : [];

$inquiryId = (int)($_POST['inquiry_id'] ?? $_GET['inquiry_id'] ?? 0);
$selectedInquiry = null;
$defaultCurrency = 'USD';

if ($inquiryId) {
    $st = $mysqli->prepare("SELECT * FROM inquiries WHERE id = ? AND status NOT IN ('Completed','Cancelled')");
    $st->bind_param('i', $inquiryId);
    $st->execute();
    $selectedInquiry = $st->get_result()->fetch_assoc();
    if ($selectedInquiry && !user_can_access_inquiry($mysqli, $me['id'], $inquiryId)) {
        $selectedInquiry = null;
        $errors[] = 'You do not have access to the selected inquiry.';
    }
    if ($selectedInquiry) {
        $defaultCurrency = $selectedInquiry['currency'] ?: 'USD';
    } elseif (!$errors) {
        $inquiryId = 0;
        $errors[] = 'The selected inquiry is no longer available.';
    }
}

// The customer-facing price is only released after admin authorisation.
$quoteBlocker = $selectedInquiry ? quotation_blocker($mysqli, $selectedInquiry) : null;
if ($quoteBlocker !== null) {
    $errors[] = $quoteBlocker;
}

/*
 * Supplier prices recorded for this inquiry, per product. These are the
 * inputs the customer price is built from - the old form prefilled only from
 * inquiry_items, so every supplier price was re-typed by hand and the two
 * sets of numbers could never be reconciled.
 *
 * $supplierQuotes[item_id] = ['comparison' => ..., 'chosen' => ...]
 */
$supplierQuotes = $selectedInquiry ? inquiry_supplier_quotes($mysqli, $inquiryId) : [];

// Admin-authorised price per product (set with "Use" on the Supplier Quotes tab).
$authorisedItems = [];
if ($selectedInquiry) {
    $aiStmt = $mysqli->prepare("SELECT id, item_name, specification, quantity, unit, admin_price, admin_price_currency, admin_message
                                  FROM inquiry_items WHERE inquiry_id = ? ORDER BY id ASC");
    $aiStmt->bind_param('i', $inquiryId);
    $aiStmt->execute();
    $authorisedItems = $aiStmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
$adminPriceByItem = array_column($authorisedItems, null, 'id');

// Line items: re-render what was posted when validation fails, otherwise
// prefill from the inquiry AND the supplier prices on record.
$lineItems = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lineItems = $_POST['items'] ?? [];
} elseif ($selectedInquiry) {
    $itemStmt = $mysqli->prepare("SELECT id AS inquiry_item_id, item_name, specification, quantity, unit,
                                         required_make AS make, required_origin AS origin
                                  FROM inquiry_items WHERE inquiry_id = ? ORDER BY id ASC");
    $itemStmt->bind_param('i', $inquiryId);
    $itemStmt->execute();
    foreach ($itemStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $it) {
        $itemKey = (int)$it['inquiry_item_id'];
        $sq = $supplierQuotes[$itemKey] ?? null;
        $chosen = $sq['chosen'] ?? null;

        /*
         * The default selling price is the authorised total spread over the
         * units on the inquiry, where an authorised price exists. A bare
         * total is not a unit rate, so this is a starting figure for the user
         * to adjust - not a decision.
         */
        $adminPrice = $adminPriceByItem[$itemKey]['admin_price'] ?? null;
        $unitPrice = $adminPrice !== null ? round((float)$adminPrice, 4) : '';
        $costPrice = $chosen ? (float)$chosen['quoted_price'] : null;

        $lineItems[] = [
            'inquiry_item_id'       => $itemKey,
            'item_name'             => $it['item_name'],
            'specification'         => $it['specification'],
            'quantity'              => $it['quantity'],
            'unit'                  => $it['unit'],
            'make'                  => $it['make'],
            'origin'                => $it['origin'],
            'unit_price'            => $unitPrice,
            'supplier_quotation_id' => $chosen['id'] ?? null,
            'cost_price'            => $costPrice,
            'cost_currency'         => $chosen['currency'] ?? null,
            'cost_basis'            => $chosen['price_basis'] ?? null,
            'supplier_name'         => $chosen['supplier_name'] ?? null,
        ];
    }
}

/** Sums the posted unit price x quantity. */
function posted_quote_total(array $lineItems): float {
    $t = 0.0;
    foreach ($lineItems as $li) {
        $qty = ($li['quantity'] ?? '') === '' ? 1 : (float)$li['quantity'];
        $prc = ($li['unit_price'] ?? '') === '' ? 0 : (float)$li['unit_price'];
        $t += $qty * $prc;
    }
    return round($t, 2);
}

/*
 * PDF offer: the customer quotation already exists as a document. Only the
 * few fields the workflow actually needs are captured (inquiry, dates,
 * currency, total and the PDF itself) - no line items are typed in.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $quoteMode === 'pdf') {
    verify_csrf();

    $quoteDate     = $_POST['quote_date'] ?? '';
    $validityUntil = trim($_POST['validity_until'] ?? '');
    $currency      = strtoupper(trim($_POST['currency'] ?? ''));
    $totalAmount   = trim($_POST['total_amount'] ?? '');
    $targetStatus  = 'Sent';  // a new quotation is sent to the customer

    if (!$inquiryId || !$selectedInquiry) $errors[] = 'Please select an inquiry for this quotation.';
    if (!$quoteDate) $errors[] = 'Quote date is required.';
    if ($currency === '') $currency = $defaultCurrency;
    if (!is_app_currency($currency)) {
        $errors[] = 'Unsupported currency "' . $currency . '". Supported: ' . implode(', ', app_currencies()) . '.';
    }
    if ($validityUntil !== '' && $quoteDate !== '' && $validityUntil < $quoteDate) {
        $errors[] = 'Valid Until cannot be earlier than the Quote Date.';
    }
    if ($totalAmount === '' || !is_numeric($totalAmount) || (float)$totalAmount < 0) {
        $errors[] = 'Enter the total amount shown on the quotation PDF.';
    }
    $postedPdfs = posted_files('quotation_pdf');
    if (!$postedPdfs) {
        $errors[] = 'Attach the customer quotation PDF.';
    }

    $uploadPath = null;
    $uploadedPdfs = [];
    if (empty($errors)) {
        $upload = attachments_upload($postedPdfs, 'quotations', ['pdf']);
        $errors = array_merge($errors, $upload['errors']);
        $uploadedPdfs = $upload['files'];
        $uploadPath = $uploadedPdfs[0]['path'] ?? null;
    }

    if (empty($errors)) {
        $quotationNo   = generate_ref($mysqli, 'customer_quotations', 'quotation_no', 'QT');
        $customerId    = $selectedInquiry['customer_id'] !== null && $selectedInquiry['customer_id'] !== ''
                            ? (int)$selectedInquiry['customer_id'] : null;
        $totalAmount   = round((float)$totalAmount, 2);
        $validityUntil = $validityUntil !== '' ? $validityUntil : null;
        $createdBy     = (int)$me['id'];

        $priceWarn = authorised_price_warning($selectedInquiry, $totalAmount, $currency);
        if ($priceWarn) $warnings[] = $priceWarn;

        $stmt = $mysqli->prepare("INSERT INTO customer_quotations
            (inquiry_id, customer_id, quotation_no, revision_no, quote_date, validity_until,
             currency, total_amount, status, attachment_path, created_by)
            VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('iissssdssi', $inquiryId, $customerId, $quotationNo, $quoteDate, $validityUntil,
                          $currency, $totalAmount, $targetStatus, $uploadPath, $createdBy);

        if (!$stmt->execute()) {
            $errors[] = 'Could not save the quotation: ' . $mysqli->error;
            delete_inquiry_files(array_column($uploadedPdfs, 'path'));
        } else {
            $newId = (int)$mysqli->insert_id;
            attachments_link($mysqli, 'quotation', $newId, $uploadedPdfs, $createdBy);
            notify_roles($mysqli, 'inquiry_pricing', $inquiryId, 'quotation_sent', [
                'quotation_no'  => $quotationNo,
                'system_ref_no' => $selectedInquiry['system_ref_no'],
                'inquiry_title' => $selectedInquiry['inquiry_title'],
            ]);

            $msg = 'Quotation ' . $quotationNo . ' saved from the uploaded PDF as "' . $targetStatus . '".';
            if ($warnings) $msg .= ' ' . implode(' ', $warnings);
            flash_set($msg);
            // Stay on the inquiry: open its Quotations tab.
            embed_redirect($inquiryId > 0
                ? APP_URL . '/inquiries/view.php?id=' . $inquiryId . '#quotes'
                : APP_URL . '/quotations/view.php?id=' . $newId);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $quoteMode !== 'pdf') {
    verify_csrf();

    $quoteDate     = $_POST['quote_date'] ?? '';
    $validityUntil = trim($_POST['validity_until'] ?? '');
    $deliveryTerms = trim($_POST['delivery_terms'] ?? '');
    $paymentTerms  = trim($_POST['payment_terms'] ?? '');
    $currency      = strtoupper(trim($_POST['currency'] ?? ''));
    $targetStatus  = 'Sent';  // a new quotation is sent to the customer

    if (!$inquiryId || !$selectedInquiry) $errors[] = 'Please select an inquiry for this quotation.';
    if (!$quoteDate) $errors[] = 'Quote date is required.';
    if ($currency === '') $currency = $defaultCurrency;
    if (!is_app_currency($currency)) {
        $errors[] = 'Unsupported currency "' . $currency . '". Supported: ' . implode(', ', app_currencies()) . '.';
    }
    if ($validityUntil !== '' && $quoteDate !== '' && $validityUntil < $quoteDate) {
        $errors[] = 'Valid Until cannot be earlier than the Quote Date.';
    }
    if ($targetStatus === 'Sent' && $validityUntil === '') {
        $warnings[] = 'This quotation has no validity date. Suppliers and buyers will have no expiry to work to.';
    }

    $cleanItems = [];
    foreach ($lineItems as $li) {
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
        $cleanItems[] = [
            'inquiry_item_id'       => isset($li['inquiry_item_id']) ? (int)$li['inquiry_item_id'] : null,
            'item_name'             => $itemName,
            'specification'         => $spec,
            'quantity'              => ($qty === '' || $qty === null) ? 1 : (float)$qty,
            'unit'                  => $unit,
            'make'                  => $make,
            'origin'                => $origin,
            'unit_price'            => ($price === '' || $price === null) ? 0 : (float)$price,
            'supplier_quotation_id' => isset($li['supplier_quotation_id']) && (int)$li['supplier_quotation_id'] > 0
                                        ? (int)$li['supplier_quotation_id'] : null,
            'cost_price'            => isset($li['cost_price']) && $li['cost_price'] !== '' && $li['cost_price'] !== null
                                        ? (float)$li['cost_price'] : null,
            'cost_currency'         => isset($li['cost_currency']) && $li['cost_currency'] !== '' ? strtoupper((string)$li['cost_currency']) : null,
            'cost_basis'            => isset($li['cost_basis']) && $li['cost_basis'] !== '' ? strtoupper((string)$li['cost_basis']) : null,
        ];
    }
    $lineItems = $cleanItems;

    if (empty($lineItems)) $errors[] = 'Add at least one line item to the quotation.';

    /*
     * Cost is never taken from the client. A line tied to an inquiry product
     * gets its cost from the supplier quote currently flagged for use - that
     * is the record of truth; a manual line has no cost.
     */
    foreach ($cleanItems as $i => $li) {
        $chosen = ($li['inquiry_item_id'] ?? 0) > 0 && isset($supplierQuotes[$li['inquiry_item_id']])
                    ? ($supplierQuotes[$li['inquiry_item_id']]['chosen'] ?? null) : null;
        $cleanItems[$i]['supplier_quotation_id'] = $chosen ? (int)$chosen['id'] : null;
        $cleanItems[$i]['cost_price']    = $chosen ? (float)$chosen['quoted_price'] : null;
        $cleanItems[$i]['cost_currency'] = $chosen ? strtoupper((string)$chosen['currency']) : null;
        $cleanItems[$i]['cost_basis']    = $chosen ? strtoupper((string)$chosen['price_basis']) : null;
    }
    $lineItems = $cleanItems;

    /*
     * Going over the authorised price used to be completely silent. It is
     * still allowed - budgets move - but it is never silent now.
     */
    if ($selectedInquiry && empty($errors)) {
        $warn = authorised_price_warning($selectedInquiry, posted_quote_total($cleanItems), $currency);
        if ($warn) {
            if ($targetStatus === 'Sent') {
                $errors[] = $warn . ' Get the price re-authorised, or lower it.';
            } else {
                $warnings[] = $warn;
            }
        }
    }

    // Lines priced below their own recorded supplier cost.
    if (empty($errors)) {
        $losing = [];
        foreach ($cleanItems as $li) {
            if ($li['cost_price'] === null) continue;
            if (strtoupper((string)$li['cost_currency']) !== $currency) continue;  // not comparable
            if ($li['unit_price'] > 0 && $li['unit_price'] < $li['cost_price']) {
                $losing[] = $li['item_name'] . ' (sold at ' . $currency . ' ' . money($li['unit_price']) . ' against a cost of ' . $currency . ' ' . money($li['cost_price']) . ')';
            }
        }
        if ($losing) {
            $msg = 'These lines are priced below the supplier cost on record: ' . implode('; ', $losing) . '.';
            if ($targetStatus === 'Sent') {
                $errors[] = $msg . ' Fix the price.';
            } else {
                $warnings[] = $msg;
            }
        }
    }

    if (empty($errors)) {
        $quotationNo = generate_ref($mysqli, 'customer_quotations', 'quotation_no', 'QT');
        $customerId  = $selectedInquiry['customer_id'];
        $totalAmount = 0;

        foreach ($lineItems as $i => $li) {
            $amount = round($li['quantity'] * $li['unit_price'], 2);
            $li['amount'] = $amount;
            $totalAmount += $amount;
            $lineItems[$i] = $li;
        }
        $totalAmount = round($totalAmount, 2);

        $validityUntil = $validityUntil !== '' ? $validityUntil : null;
        $esc = fn(string $v): string => $mysqli->real_escape_string($v);

        /*
         * Inline SQL rather than bind_param: the nullable numeric columns
         * (cost_price, margin_amount, margin_percent) must be real NULLs, not
         * the 0.00 that bind_param coerces null into. A forgotten cost must
         * not be indistinguishable from a zero-cost sale.
         */
        $customerId = $selectedInquiry['customer_id'] !== null && $selectedInquiry['customer_id'] !== ''
                        ? (int)$selectedInquiry['customer_id'] : null;
        $headerSql = "INSERT INTO customer_quotations
            (inquiry_id, customer_id, quotation_no, revision_no, quote_date, validity_until,
             delivery_terms, payment_terms, currency, total_amount, status, created_by)
            VALUES ("
            . (int)$inquiryId . ", "
            . ($customerId === null ? 'NULL' : (int)$customerId) . ", "
            . "'" . $esc($quotationNo) . "', 1, "
            . "'" . $esc($quoteDate) . "', "
            . ($validityUntil === null ? 'NULL' : "'" . $esc($validityUntil) . "'") . ", "
            . "'" . $esc($deliveryTerms) . "', "
            . "'" . $esc($paymentTerms) . "', "
            . "'" . $esc($currency) . "', "
            . number_format($totalAmount, 2, '.', '') . ", "
            . "'" . $esc($targetStatus) . "', "
            . (int)$me['id'] . ")";

        // Item rows are built AFTER the header insert (below) because their
        // quotation_id must be the real insert id, not an undefined variable.

        $mysqli->begin_transaction();
        if (!$mysqli->query($headerSql)) {
            $mysqli->rollback();
            $errors[] = 'Could not save the quotation header: ' . $mysqli->error;
        } else {
            $newId = (int)$mysqli->insert_id;

            $itemRows = [];
            foreach ($lineItems as $li) {
                // Margin is only computed when cost and sale are in one currency;
                // otherwise the number would be a fiction.
                $marginAmt = null; $marginPct = null;
                if ($li['cost_price'] !== null && strtoupper((string)$li['cost_currency']) === $currency) {
                    $marginAmt = round($li['unit_price'] - $li['cost_price'], 2);
                    if ((float)$li['unit_price'] > 0) {
                        $marginPct = round(($marginAmt / (float)$li['unit_price']) * 100, 2);
                    }
                }

                $itemId    = isset($li['inquiry_item_id']) && (int)$li['inquiry_item_id'] > 0 ? (int)$li['inquiry_item_id'] : null;
                $quoteId   = isset($li['supplier_quotation_id']) && (int)$li['supplier_quotation_id'] > 0 ? (int)$li['supplier_quotation_id'] : null;
                $costPrice = $li['cost_price'] ?? null;
                $costCur   = !empty($li['cost_currency']) ? strtoupper((string)$li['cost_currency']) : null;
                $costBasis = !empty($li['cost_basis']) ? strtoupper((string)$li['cost_basis']) : null;

                $itemRows[] = "("
                    . (int)$newId . ", "
                    . "'" . $esc($li['item_name']) . "', "
                    . "'" . $esc((string)($li['specification'] ?? '')) . "', "
                    . (float)$li['quantity'] . ", "
                    . "'" . $esc((string)($li['unit'] ?? '')) . "', "
                    . "'" . $esc((string)($li['make'] ?? '')) . "', "
                    . "'" . $esc((string)($li['origin'] ?? '')) . "', "
                    . number_format((float)$li['unit_price'], 2, '.', '') . ", "
                    . number_format((float)$li['amount'], 2, '.', '') . ", "
                    . ($itemId === null ? 'NULL' : (int)$itemId) . ", "
                    . ($quoteId === null ? 'NULL' : (int)$quoteId) . ", "
                    . ($costPrice === null ? 'NULL' : number_format((float)$costPrice, 2, '.', '')) . ", "
                    . ($costCur === null ? 'NULL' : "'" . $esc($costCur) . "'") . ", "
                    . ($costBasis === null ? 'NULL' : "'" . $esc($costBasis) . "'") . ", "
                    . ($marginAmt === null ? 'NULL' : number_format((float)$marginAmt, 2, '.', '')) . ", "
                    . ($marginPct === null ? 'NULL' : number_format((float)$marginPct, 4, '.', '')) . ")";
            }
            $itemsSql = "INSERT INTO quotation_items
                (quotation_id, item_name, specification, quantity, unit, make, origin, unit_price, amount,
                 inquiry_item_id, supplier_quotation_id, cost_price, cost_currency, cost_basis,
                 margin_amount, margin_percent)
                VALUES " . implode(', ', $itemRows);

            if (!empty($itemRows) && !$mysqli->query($itemsSql)) {
                $mysqli->rollback();
                $errors[] = 'Could not save the quotation lines: ' . $mysqli->error;
            } else {
                $mysqli->commit();
            }
        }

        /*
         * The status is NOT changed here any more. Creating a quotation used
         * to move the inquiry to 'Price Awaiting', which both duplicated the
         * "Mark Work Completed" transition and - when an admin had already
         * authorised the price - could skip the gate entirely. The inquiry
         * only moves via its own workflow actions.
         */
        if (empty($errors)) {
            notify_roles($mysqli, 'inquiry_pricing', $inquiryId, 'quotation_sent', [
                'quotation_no'  => $quotationNo,
                'system_ref_no' => $selectedInquiry['system_ref_no'],
                'inquiry_title' => $selectedInquiry['inquiry_title'],
            ]);

            $msg = 'Quotation ' . $quotationNo . ' created as "' . $targetStatus . '".';
            if ($warnings) $msg .= ' ' . implode(' ', $warnings);
            flash_set($msg);
            // Stay on the inquiry: open its Quotations tab.
            embed_redirect($inquiryId > 0
                ? APP_URL . '/inquiries/view.php?id=' . $inquiryId . '#quotes'
                : APP_URL . '/quotations/view.php?id=' . $newId);
        }
    }
}

$customerName = ($selectedInquiry && can('customer_identity')) ? customer_name($mysqli, (int)$selectedInquiry['customer_id']) : null;
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$previewTotal = $selectedInquiry ? posted_quote_total($lineItems) : 0.0;
$previewCur   = $isPost ? strtoupper(trim($_POST['currency'] ?? $defaultCurrency)) : $defaultCurrency;
$authWarn = $selectedInquiry ? authorised_price_warning($selectedInquiry, $previewTotal, $previewCur) : null;
$pdfCur = ($quoteMode === 'pdf' && $isPost) ? strtoupper(trim($_POST['currency'] ?? $defaultCurrency)) : $defaultCurrency;
?>

<div class="page-header">
    <div>
        <h1 class="page-title">New Quotation</h1>
        <p class="page-subtitle">Build the customer quotation in the system, or upload the ready-made quotation PDF.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/quotations/index.php" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
<?php foreach ($warnings as $w): ?><div class="alert"><?= h($w) ?></div><?php endforeach; ?>

<?php if ($authWarn && !in_array($authWarn, $warnings, true)): ?>
    <div class="alert"><?= h($authWarn) ?></div>
<?php endif; ?>

<div class="form-section">
    <h2 class="form-section-title">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/></svg>
        Offer Format
    </h2>
    <div style="display:flex; gap:10px; flex-wrap:wrap;">
        <button type="button" id="modeManualBtn" class="btn <?= $quoteMode === 'manual' ? 'btn-primary' : 'btn-outline' ?>" onclick="setQuoteMode('manual')">Build quotation in system</button>
        <button type="button" id="modePdfBtn" class="btn <?= $quoteMode === 'pdf' ? 'btn-primary' : 'btn-outline' ?>" onclick="setQuoteMode('pdf')">Upload quotation PDF</button>
    </div>
    <p class="text-muted" style="margin:10px 0 0; font-size:0.85rem;">
        Use “Upload quotation PDF” to attach the ready-made customer quotation with only the key details — no line items need to be typed in.
    </p>
</div>

<div id="manualQuotePane"<?= $quoteMode === 'pdf' ? ' style="display:none;"' : '' ?>>
<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="quote_mode" value="manual">
    <?php if (is_embed()): ?><input type="hidden" name="embed" value="1"><?php endif; ?>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            Quotation Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Inquiry <span class="req">*</span></label>
                <select name="inquiry_id" onchange="if(this.value) window.location='<?= APP_URL ?>/quotations/create.php?<?= is_embed() ? 'embed=1&' : '' ?>inquiry_id=' + this.value;" required>
                    <option value="">-- Select --</option>
                    <?php foreach ($inqList as $inq): ?>
                        <option value="<?= (int)$inq['id'] ?>" <?= $inquiryId === (int)$inq['id'] ? 'selected' : '' ?>>
                            <?= h($inq['system_ref_no'] . ' — ' . $inq['inquiry_title']) ?>
                            (<?= h($inq['status']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($selectedInquiry && $errors === [] && $selectedInquiry['authorized_price'] !== null):
                    $pbName = null;
                    if (!empty($selectedInquiry['price_authorized_by'])) {
                        $pbRes = $mysqli->prepare("SELECT name FROM users WHERE id = ?");
                        $pbRes->bind_param('i', $selectedInquiry['price_authorized_by']);
                        $pbRes->execute();
                        $pbName = $pbRes->get_result()->fetch_row()[0] ?? null;
                    }
                ?>
                    <p class="text-muted" style="margin:6px 0 0; font-size:0.8rem;">
                        Authorised price:
                        <strong><?= h(money($selectedInquiry['authorized_price'])) ?> <?= h($selectedInquiry['currency']) ?><?= !empty($selectedInquiry['authorized_price_unit']) ? ' / ' . h($selectedInquiry['authorized_price_unit']) : '' ?></strong>
                        by <?= h($pbName ?: 'an admin') ?>
                        on <?= $selectedInquiry['price_authorized_at'] ? h(date('d M Y', strtotime($selectedInquiry['price_authorized_at']))) : '-' ?>
                    </p>
                    <?php if (!empty($selectedInquiry['pricing_instructions'])): ?>
                    <p class="text-muted" style="margin:4px 0 0; font-size:0.8rem;">
                        Instructions: <?= nl2br(h($selectedInquiry['pricing_instructions'])) ?>
                    </p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($selectedInquiry && $authorisedItems): ?>
                    <div class="table-container" style="margin-top:8px;">
                        <table class="table" style="font-size:0.85rem;">
                            <thead><tr><th>Product</th><th>Qty</th><th>Authorised Price</th><th>Total</th><th>Message</th></tr></thead>
                            <tbody>
                            <?php foreach ($authorisedItems as $ai):
                                $aiCur = $ai['admin_price_currency'] ?: ($selectedInquiry['currency'] ?: 'USD');
                            ?>
                                <tr>
                                    <td><?= h($ai['item_name']) ?><?php if (trim((string)$ai['specification']) !== ''): ?><small class="text-muted" style="display:block;"><?= h($ai['specification']) ?></small><?php endif; ?></td>
                                    <td class="text-nowrap"><?= h(money((float)$ai['quantity'])) ?> <?= h((string)$ai['unit']) ?></td>
                                    <?php if ($ai['admin_price'] !== null): ?>
                                        <td class="text-nowrap"><strong><?= h($aiCur) ?> <?= h(money((float)$ai['admin_price'])) ?></strong></td>
                                        <td class="text-nowrap"><?= h($aiCur) ?> <?= h(money((float)$ai['admin_price'] * (float)$ai['quantity'])) ?></td>
                                    <?php else: ?>
                                        <td><span class="text-muted">Not set</span></td><td>-</td>
                                    <?php endif; ?>
                                    <td><?= trim((string)$ai['admin_message']) !== '' ? '<span style="color:var(--red, #dc2626);">' . nl2br(h($ai['admin_message'])) . '</span>' : '<span class="text-muted">-</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <div class="field">
                <label>Customer</label>
                <input type="text" value="<?= h($customerName ?: (can('customer_identity') ? 'Select an inquiry to auto-fill' : '-')) ?>" readonly>
            </div>
            <div class="field">
                <label>Quote Date <span class="req">*</span></label>
                <input type="date" name="quote_date" value="<?= h($_POST['quote_date'] ?? date('Y-m-d')) ?>" required>
            </div>
            <div class="field">
                <label>Valid Until</label>
                <input type="date" name="validity_until" value="<?= h($_POST['validity_until'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Currency</label>
                <select name="currency" id="currencySelect" onchange="recalcTotals()">
                    <?php foreach (app_currencies() as $cur): ?>
                        <option value="<?= h($cur) ?>" <?= (($_POST['currency'] ?? $defaultCurrency) === $cur) ? 'selected' : '' ?>><?= h($cur) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Delivery Terms</label>
                <input type="text" name="delivery_terms" value="<?= h($_POST['delivery_terms'] ?? '') ?>" placeholder="e.g. CIF Karachi within 6 weeks">
            </div>
            <div class="field">
                <label>Payment Terms</label>
                <input type="text" name="payment_terms" value="<?= h($_POST['payment_terms'] ?? '') ?>" placeholder="e.g. 30% advance, 70% on delivery">
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a8 8 0 1 0-3 6.24"/><line x1="21" y1="5" x2="21" y2="9"/><line x1="21" y1="5" x2="17" y2="5"/></svg>
            Line Items
        </h2>

        <?php if ($supplierQuotes): ?>
            <div class="alert" style="margin-bottom:12px;">
                Supplier prices on file for <?= count($supplierQuotes) ?> product<?= count($supplierQuotes) === 1 ? '' : 's' ?>.
                The selected supplier's cost is carried into each line so the margin is visible before you send anything.
            </div>
        <?php elseif ($selectedInquiry): ?>
            <div class="alert">
                No supplier prices are on record for this inquiry. Enter the line items and selling prices manually below.
            </div>
        <?php endif; ?>

        <div style="overflow-x:auto;">
        <table class="table" id="quoteItems">
            <thead>
                <tr>
                    <th style="width:24px">#</th>
                    <th>Item Name <span class="req">*</span></th>
                    <th>Specification</th>
                    <th style="width:90px">Qty</th>
                    <th style="width:80px">Unit</th>
                    <th style="width:120px">Make</th>
                    <th style="width:110px">Origin</th>
                    <th style="width:120px">Unit Price</th>
                    <th style="width:150px">Cost (from supplier)</th>
                    <th style="width:110px">Margin</th>
                    <th style="width:80px"></th>
                </tr>
            </thead>
            <tbody id="quoteItemsBody">
                <?php $rowNo = 0; foreach ($lineItems as $li): $rowNo++;
                    $costP = isset($li['cost_price']) && $li['cost_price'] !== '' && $li['cost_price'] !== null ? (float)$li['cost_price'] : null;
                    $curP  = isset($li['cost_currency']) && $li['cost_currency'] !== '' ? strtoupper((string)$li['cost_currency']) : null;
                ?>
                    <tr class="quote-item-row">
                        <td class="text-muted"><?= $rowNo ?></td>
                        <td>
                            <input type="text" name="items[<?= $rowNo - 1 ?>][item_name]" value="<?= h($li['item_name'] ?? '') ?>" required>
                            <input type="hidden" name="items[<?= $rowNo - 1 ?>][inquiry_item_id]" value="<?= (int)($li['inquiry_item_id'] ?? 0) ?>">
                        </td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][specification]" value="<?= h($li['specification'] ?? '') ?>"></td>
                        <td><input type="number" name="items[<?= $rowNo - 1 ?>][quantity]" value="<?= h($li['quantity'] ?? '') ?>" step="0.001" min="0" oninput="recalcTotals()"></td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][unit]" value="<?= h($li['unit'] ?? '') ?>"></td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][make]" value="<?= h($li['make'] ?? '') ?>"></td>
                        <td><input type="text" name="items[<?= $rowNo - 1 ?>][origin]" value="<?= h($li['origin'] ?? '') ?>"></td>
                        <td><input type="number" name="items[<?= $rowNo - 1 ?>][unit_price]" value="<?= h($li['unit_price'] ?? '') ?>" step="0.01" min="0" oninput="recalcTotals()"></td>
                        <td>
                            <?php if ($costP !== null): ?>
                                <input type="text" name="items[<?= $rowNo - 1 ?>][cost_price]" value="<?= h((string)$costP) ?>" step="0.01" readonly
                                       style="background:var(--surface-alt);">
                                <input type="hidden" name="items[<?= $rowNo - 1 ?>][cost_currency]" value="<?= h($curP ?: '') ?>">
                                <input type="hidden" name="items[<?= $rowNo - 1 ?>][cost_basis]" value="<?= h($li['cost_basis'] ?? '') ?>">
                                <input type="hidden" name="items[<?= $rowNo - 1 ?>][supplier_quotation_id]" value="<?= (int)($li['supplier_quotation_id'] ?? 0) ?>">
                                <div class="text-muted" style="font-size:0.75rem;">
                                    <?= h($li['supplier_name'] ?? '') ?> &middot; <?= h($curP ?: '') ?> <?= h($li['cost_basis'] ?? '') ?>
                                </div>
                            <?php else: ?>
                                <span class="text-muted" style="font-size:0.85rem;">no supplier quote</span>
                            <?php endif; ?>
                        </td>
                        <td class="margin-cell" data-cost="<?= $costP ?? '' ?>" data-currency="<?= h($curP ?: '') ?>">&mdash;</td>
                        <td><button type="button" class="btn btn-outline btn-sm" onclick="removeItemRow(this)">Remove</button></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rowNo === 0): ?>
                    <tr class="quote-item-row">
                        <td class="text-muted">1</td>
                        <td><input type="text" name="items[0][item_name]" value="" required></td>
                        <td><input type="text" name="items[0][specification]" value=""></td>
                        <td><input type="number" name="items[0][quantity]" value="" step="0.001" min="0" oninput="recalcTotals()"></td>
                        <td><input type="text" name="items[0][unit]" value=""></td>
                        <td><input type="text" name="items[0][make]" value=""></td>
                        <td><input type="text" name="items[0][origin]" value=""></td>
                        <td><input type="number" name="items[0][unit_price]" value="" step="0.01" min="0" oninput="recalcTotals()"></td>
                        <td><span class="text-muted" style="font-size:0.85rem;">no supplier quote</span></td>
                        <td class="margin-cell">&mdash;</td>
                        <td><button type="button" class="btn btn-outline btn-sm" onclick="removeItemRow(this)">Remove</button></td>
                    </tr>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th colspan="7" class="text-right">Total</th>
                    <th id="previewTotal" colspan="4"><?= h($previewCur) ?> <?= h(money($previewTotal)) ?></th>
                </tr>
            </tfoot>
        </table>
        </div>
        <button type="button" class="btn btn-outline btn-sm" onclick="addItemRow()">+ Add Row</button>
    </div>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit" name="save_sent" value="1"<?= $quoteBlocker !== null ? ' disabled' : '' ?>>Save &amp; Send to Customer</button>
        <?php if (is_embed()): ?>
            <button type="button" class="btn btn-outline" onclick="window.top.postMessage('close-quote-popup', '*')">Cancel</button>
        <?php else: ?>
            <a class="btn btn-outline" href="<?= APP_URL ?>/quotations/index.php">Cancel</a>
        <?php endif; ?>
    </div>
</form>
</div>

<div id="pdfQuotePane"<?= $quoteMode === 'manual' ? ' style="display:none;"' : '' ?>>
<form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="quote_mode" value="pdf">
    <?php if (is_embed()): ?><input type="hidden" name="embed" value="1"><?php endif; ?>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            Upload Quotation PDF
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Inquiry <span class="req">*</span></label>
                <select name="inquiry_id" onchange="if(this.value) window.location='<?= APP_URL ?>/quotations/create.php?<?= is_embed() ? 'embed=1&' : '' ?>mode=pdf&inquiry_id=' + this.value;" required>
                    <option value="">-- Select --</option>
                    <?php foreach ($inqList as $inq): ?>
                        <option value="<?= (int)$inq['id'] ?>" <?= $inquiryId === (int)$inq['id'] ? 'selected' : '' ?>>
                            <?= h($inq['system_ref_no'] . ' — ' . $inq['inquiry_title']) ?>
                            (<?= h($inq['status']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($selectedInquiry && $selectedInquiry['authorized_price'] !== null): ?>
                    <p class="text-muted" style="margin:6px 0 0; font-size:0.8rem;">
                        Authorised price:
                        <strong><?= h(money($selectedInquiry['authorized_price'])) ?> <?= h($selectedInquiry['currency']) ?><?= !empty($selectedInquiry['authorized_price_unit']) ? ' / ' . h($selectedInquiry['authorized_price_unit']) : '' ?></strong>
                    </p>
                    <?php if (!empty($selectedInquiry['pricing_instructions'])): ?>
                    <p class="text-muted" style="margin:4px 0 0; font-size:0.8rem;">
                        Instructions: <?= nl2br(h($selectedInquiry['pricing_instructions'])) ?>
                    </p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($selectedInquiry && $authorisedItems): ?>
                    <div class="table-container" style="margin-top:8px;">
                        <table class="table" style="font-size:0.85rem;">
                            <thead><tr><th>Product</th><th>Qty</th><th>Authorised Price</th><th>Total</th><th>Message</th></tr></thead>
                            <tbody>
                            <?php foreach ($authorisedItems as $ai):
                                $aiCur = $ai['admin_price_currency'] ?: ($selectedInquiry['currency'] ?: 'USD');
                            ?>
                                <tr>
                                    <td><?= h($ai['item_name']) ?><?php if (trim((string)$ai['specification']) !== ''): ?><small class="text-muted" style="display:block;"><?= h($ai['specification']) ?></small><?php endif; ?></td>
                                    <td class="text-nowrap"><?= h(money((float)$ai['quantity'])) ?> <?= h((string)$ai['unit']) ?></td>
                                    <?php if ($ai['admin_price'] !== null): ?>
                                        <td class="text-nowrap"><strong><?= h($aiCur) ?> <?= h(money((float)$ai['admin_price'])) ?></strong></td>
                                        <td class="text-nowrap"><?= h($aiCur) ?> <?= h(money((float)$ai['admin_price'] * (float)$ai['quantity'])) ?></td>
                                    <?php else: ?>
                                        <td><span class="text-muted">Not set</span></td><td>-</td>
                                    <?php endif; ?>
                                    <td><?= trim((string)$ai['admin_message']) !== '' ? '<span style="color:var(--red, #dc2626);">' . nl2br(h($ai['admin_message'])) . '</span>' : '<span class="text-muted">-</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <div class="field">
                <label>Customer</label>
                <input type="text" value="<?= h($customerName ?: (can('customer_identity') ? 'Select an inquiry to auto-fill' : '-')) ?>" readonly>
            </div>
            <div class="field field-full">
                <label>Quotation PDF <span class="req">*</span></label>
                <?= attachment_picker('quotation_pdf', 'application/pdf,.pdf', [], true) ?>
                <span class="hint">PDF only. Up to 5 files, 10 MB each.</span>
            </div>
            <div class="field">
                <label>Quote Date <span class="req">*</span></label>
                <input type="date" name="quote_date" value="<?= h($quoteMode === 'pdf' && $isPost ? ($_POST['quote_date'] ?? '') : date('Y-m-d')) ?>" required>
            </div>
            <div class="field">
                <label>Valid Until</label>
                <input type="date" name="validity_until" value="<?= h($quoteMode === 'pdf' && $isPost ? ($_POST['validity_until'] ?? '') : '') ?>">
            </div>
            <div class="field">
                <label>Currency</label>
                <select name="currency">
                    <?php foreach (app_currencies() as $cur): ?>
                        <option value="<?= h($cur) ?>" <?= $pdfCur === $cur ? 'selected' : '' ?>><?= h($cur) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Total Amount <span class="req">*</span></label>
                <input type="number" name="total_amount" step="0.01" min="0" required
                       value="<?= h($quoteMode === 'pdf' && $isPost ? ($_POST['total_amount'] ?? '') : ($selectedInquiry['authorized_price'] ?? '')) ?>">
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit" name="save_sent" value="1"<?= $quoteBlocker !== null ? ' disabled' : '' ?>>Save &amp; Send to Customer</button>
        <?php if (is_embed()): ?>
            <button type="button" class="btn btn-outline" onclick="window.top.postMessage('close-quote-popup', '*')">Cancel</button>
        <?php else: ?>
            <a class="btn btn-outline" href="<?= APP_URL ?>/quotations/index.php">Cancel</a>
        <?php endif; ?>
    </div>
</form>
</div>

<script>
function setQuoteMode(mode) {
    var manualPane = document.getElementById('manualQuotePane');
    var pdfPane = document.getElementById('pdfQuotePane');
    var manualBtn = document.getElementById('modeManualBtn');
    var pdfBtn = document.getElementById('modePdfBtn');
    var isPdf = mode === 'pdf';
    manualPane.style.display = isPdf ? 'none' : '';
    pdfPane.style.display = isPdf ? '' : 'none';
    manualBtn.className = 'btn ' + (isPdf ? 'btn-outline' : 'btn-primary');
    pdfBtn.className = 'btn ' + (isPdf ? 'btn-primary' : 'btn-outline');
    var url = new URL(window.location.href);
    url.searchParams.set('mode', mode);
    window.history.replaceState({}, '', url);
}
function addItemRow() {
    var tbody = document.getElementById('quoteItemsBody');
    var tr = document.createElement('tr');
    tr.className = 'quote-item-row';
    var n = tbody.getElementsByTagName('tr').length + 1;
    var i = n - 1;
    tr.innerHTML =
        '<td class="text-muted">' + n + '</td>' +
        '<td><input type="text" name="items[' + i + '][item_name]" required>' +
        '<input type="hidden" name="items[' + i + '][inquiry_item_id]" value="0"></td>' +
        '<td><input type="text" name="items[' + i + '][specification]"></td>' +
        '<td><input type="number" name="items[' + i + '][quantity]" step="0.001" min="0" oninput="recalcTotals()"></td>' +
        '<td><input type="text" name="items[' + i + '][unit]"></td>' +
        '<td><input type="text" name="items[' + i + '][make]"></td>' +
        '<td><input type="text" name="items[' + i + '][origin]"></td>' +
        '<td><input type="number" name="items[' + i + '][unit_price]" step="0.01" min="0" oninput="recalcTotals()"></td>' +
        '<td><span class="text-muted" style="font-size:0.85rem;">no supplier quote</span></td>' +
        '<td class="margin-cell">&mdash;</td>' +
        '<td><button type="button" class="btn btn-outline btn-sm" onclick="removeItemRow(this)">Remove</button></td>';
    tbody.appendChild(tr);
    recalcTotals();
}
function removeItemRow(btn) {
    var tbody = document.getElementById('quoteItemsBody');
    if (tbody.getElementsByTagName('tr').length > 1) {
        btn.closest('tr').remove();
        reindexRows();
        recalcTotals();
    }
}
function reindexRows() {
    document.querySelectorAll('#quoteItemsBody tr').forEach(function (tr, idx) {
        tr.cells[0].textContent = idx + 1;
        tr.querySelectorAll('input').forEach(function (inp) {
            inp.name = inp.name.replace(/^items\[\d*\]/, 'items[' + idx + ']');
        });
    });
}

/*
 * Live total and per-line margin. Margin is deliberately left blank when the
 * cost and the sale are in different currencies - showing a number there
 * would be arithmetic on incomparable figures.
 */
function recalcTotals() {
    var cur = (document.getElementById('currencySelect') || {}).value || '';
    var total = 0;
    document.querySelectorAll('#quoteItemsBody tr').forEach(function (tr) {
        var qtyEl  = tr.querySelector('input[name$="[quantity]"]');
        var priceEl= tr.querySelector('input[name$="[unit_price]"]');
        var qty  = qtyEl && qtyEl.value !== '' ? parseFloat(qtyEl.value) : 1;
        var prc  = priceEl ? (parseFloat(priceEl.value) || 0) : 0;
        total += (isNaN(qty) ? 1 : qty) * prc;

        var cell = tr.querySelector('.margin-cell');
        if (!cell) return;
        var cost = parseFloat(cell.getAttribute('data-cost'));
        var costCur = cell.getAttribute('data-currency');
        if (isNaN(cost) || !costCur) { cell.textContent = '—'; return; }
        if (costCur !== cur) { cell.textContent = '—'; cell.title = 'Cost is in ' + costCur + ', sale in ' + cur + ' - not comparable'; return; }
        var m = prc - cost;
        var pct = prc > 0 ? (m / prc) * 100 : 0;
        cell.textContent = m.toFixed(2) + ' (' + pct.toFixed(1) + '%)';
        cell.className = 'margin-cell ' + (m < 0 ? 'text-danger' : 'text-success');
    });
    var out = document.getElementById('previewTotal');
    if (out) out.textContent = cur + ' ' + total.toFixed(2);
}
document.addEventListener('DOMContentLoaded', function () { reindexRows(); recalcTotals(); });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

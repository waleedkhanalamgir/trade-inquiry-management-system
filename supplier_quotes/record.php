<?php
$pageTitle = 'Supplier Quotations';
require_once __DIR__ . '/../includes/header.php';
require_can('supplier_quotes_manage');

$me     = current_user();
$errors = [];
$maxAttachmentBytes = MAX_ATTACHMENT_BYTES;
$attachmentExt = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'msg'];
$priceBasisOptions = ['EXW', 'FOB', 'CIF'];

$itemId = (int)($_GET['inquiry_item_id'] ?? ($_POST['inquiry_item_id'] ?? 0));
if (!$itemId) { http_response_code(400); not_found('Product'); }

$itemStmt = $mysqli->prepare(
    "SELECT ii.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.assigned_to, i.status AS inquiry_status,
            i.currency AS inquiry_currency
       FROM inquiry_items ii
       JOIN inquiries i ON i.id = ii.inquiry_id
      WHERE ii.id = ?"
);
$itemStmt->bind_param('i', $itemId);
$itemStmt->execute();
$item = $itemStmt->get_result()->fetch_assoc();
if (!$item) { not_found('Product'); }

if (!can('inquiry_view_all') && !user_can_access_inquiry($mysqli, (int)$me['id'], (int)$item['inquiry_id'])) {
    http_response_code(403);
    die('You do not have access to this inquiry.');
}

$inquiryId     = (int)$item['inquiry_id'];
$inquiryClosed = is_terminal_status((string)$item['inquiry_status']);

$returnTo = trim((string)($_POST['return_to'] ?? $_GET['return_to'] ?? ''));
$selfUrl  = APP_URL . '/supplier_quotes/record.php?inquiry_item_id=' . $itemId;
$returnUrl = $selfUrl;
if ($returnTo === 'inquiry') {
    $returnUrl = APP_URL . '/inquiries/view.php?id=' . $inquiryId . '#supplier-quotes';
} else {
    $referer = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    if ($referer !== '' && strpos($referer, APP_URL . '/') === 0) {
        $returnUrl = $referer;
    }
    $postedReturnUrl = trim((string)($_POST['return_url'] ?? $_GET['return_url'] ?? ''));
    if ($postedReturnUrl !== '' && strpos($postedReturnUrl, APP_URL . '/') === 0) {
        $returnUrl = $postedReturnUrl;
    }
}

$unitOptions = supplier_unit_options();

$unitKey = static function (string $value): string {
    $value = trim($value);
    $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    return rtrim($value, '.');
};

$unitLookup = [];
foreach ($unitOptions as $u) {
    $unitLookup[$unitKey($u)] = $u;
}
$unitAliases = [
    'kgs' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg', 'kilo' => 'kg', 'kilos' => 'kg',
    'gm' => 'g', 'gms' => 'g', 'gram' => 'g', 'grams' => 'g',
    'tons' => 'ton', 'tonne' => 'ton', 'tonnes' => 'ton', 'mt' => 'ton',
    'ltr' => 'litre', 'ltrs' => 'litre', 'l' => 'litre', 'litres' => 'litre',
    'liters' => 'liter',
    'milliliter' => 'ml', 'milliliters' => 'ml', 'millilitre' => 'ml', 'millilitres' => 'ml',
    'm' => 'meter', 'meters' => 'meter', 'metre' => 'meter', 'metres' => 'meter',
    'feet' => 'ft', 'foot' => 'ft',
    'pc' => 'pcs', 'nos' => 'pcs', 'no' => 'pcs',
    'pieces' => 'piece', 'sets' => 'set', 'boxes' => 'box', 'bags' => 'bag',
    'drums' => 'drum', 'rolls' => 'roll', 'pairs' => 'pair',
    'dozens' => 'dozen', 'doz' => 'dozen',
    'packs' => 'pack', 'pkt' => 'pack', 'packet' => 'pack', 'packets' => 'pack',
    'cartons' => 'carton', 'ctn' => 'carton', 'ctns' => 'carton',
    'bundles' => 'bundle', 'sheets' => 'sheet', 'lengths' => 'length',
    'units' => 'unit', 'lots' => 'lot',
];
foreach ($unitAliases as $alias => $canonical) {
    $aliasKey = $unitKey($alias);
    if (!isset($unitLookup[$aliasKey])) {
        $unitLookup[$aliasKey] = $canonical;
    }
}

$nameKey = static function (string $name): string {
    $name = trim($name);
    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
};

$inquiryItems = [];
$inquiryItemsById = [];
$inquiryItemsByName = [];
$itemsStmt = $mysqli->prepare(
    "SELECT id, item_name, specification, quantity, unit
       FROM inquiry_items
      WHERE inquiry_id = ?
      ORDER BY id"
);
$itemsStmt->bind_param('i', $inquiryId);
$itemsStmt->execute();
$itemsResult = $itemsStmt->get_result();
while ($ii = $itemsResult->fetch_assoc()) {
    $inquiryItems[] = $ii;
    $inquiryItemsById[(int)$ii['id']] = $ii;
    $key = $nameKey((string)$ii['item_name']);
    if ($key !== '') {
        if (!isset($inquiryItemsByName[$key])) $inquiryItemsByName[$key] = $ii;
    }
}

$editId = (int)($_POST['edit_quote_id'] ?? ($_GET['edit'] ?? 0));

/* ── POST actions ─────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if ($inquiryClosed) {
        flash_set('This inquiry is ' . strtolower((string)$item['inquiry_status']) . ' and can no longer be changed.', 'error');
        header('Location: ' . $returnUrl);
        exit;
    }

    if (isset($_POST['save_quotes'])) {
        $supplierName = trim((string)($_POST['supplier_name'] ?? ''));
        $notes        = trim((string)($_POST['notes'] ?? ''));
        $notesValue   = $notes !== '' ? $notes : null;
        $technicalNote  = trim((string)($_POST['technical_compliance'] ?? ''));
        $technicalValue = $technicalNote !== '' ? $technicalNote : null;
        $rows         = $_POST['products'] ?? [];
        $validated    = [];
        $seenItems    = [];
        $seenNewNames = [];

        if ($supplierName === '') {
            $errors[] = 'Enter the supplier name.';
        }
        if (!is_array($rows) || !$rows) {
            $errors[] = 'Add at least one product.';
        }

        foreach ((array)$rows as $rowIdx => $row) {
            if (!is_array($row)) continue;

            $rowItemId = (int)($row['inquiry_item_id'] ?? 0);
            $rowName   = trim((string)($row['item_name'] ?? ''));
            if ($rowName === '' && $rowItemId > 0 && isset($inquiryItemsById[$rowItemId])) {
                $rowName = (string)$inquiryItemsById[$rowItemId]['item_name'];
            }
            if ($rowName === '') {
                $errors[] = 'Enter a product name for each row.';
                continue;
            }
            if (strlen($rowName) > 200) {
                $errors[] = 'Product name must be 200 characters or fewer.';
                continue;
            }
            $rowItem = null;
            if ($rowItemId > 0 && isset($inquiryItemsById[$rowItemId])) {
                $candidate = $inquiryItemsById[$rowItemId];
                if ($nameKey((string)$candidate['item_name']) === $nameKey($rowName)) {
                    $rowItem = $candidate;
                }
            }
            if (!$rowItem) {
                $rowItem = $inquiryItemsByName[$nameKey($rowName)] ?? null;
            }
            $rowLabel = $rowItem ? (string)$rowItem['item_name'] : $rowName;

            $priceRaw = trim((string)($row['quoted_price'] ?? ''));
            $clean    = str_replace([',', ' ', "\u{00A0}"], '', $priceRaw);
            if ($clean === '' || !is_numeric($clean) || (float)$clean <= 0) {
                $errors[] = 'Enter a unit price greater than zero for "' . $rowLabel . '".';
                continue;
            }

            $qtyRaw = str_replace([',', ' ', "\u{00A0}"], '', trim((string)($row['quantity'] ?? '')));
            if ($qtyRaw === '') $qtyRaw = $rowItem ? (string)$rowItem['quantity'] : '1';
            if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0) {
                $errors[] = 'Enter a quantity greater than zero for "' . $rowLabel . '".';
                continue;
            }

            $unitChoice = trim((string)($row['unit'] ?? ''));
            $unit       = $unitChoice === '__other'
                ? trim((string)($row['unit_other'] ?? ''))
                : $unitChoice;
            if ($unitChoice === '__other' && $unit === '') {
                $errors[] = 'Enter the custom unit for "' . $rowLabel . '".';
                continue;
            }
            if ($unitChoice !== '__other' && $unitChoice !== '' && !in_array($unitChoice, $unitOptions, true)) {
                $errors[] = 'Select a valid unit for "' . $rowLabel . '".';
                continue;
            }
            if ($unit !== '' && strlen($unit) > 30) {
                $errors[] = 'Unit must be 30 characters or fewer for "' . $rowLabel . '".';
                continue;
            }

            $currency = strtoupper(trim((string)($row['currency'] ?? '')));
            if ($currency === '') $currency = $item['inquiry_currency'] ?: 'USD';
            if (!is_app_currency($currency)) {
                $errors[] = 'Select a supported currency for "' . $rowLabel . '".';
                continue;
            }

            $priceBasis = strtoupper(trim((string)($row['price_basis'] ?? '')));
            if ($priceBasis === '') $priceBasis = 'EXW';
            if (!in_array($priceBasis, $priceBasisOptions, true)) {
                $errors[] = 'Select a valid price basis for "' . $rowLabel . '".';
                continue;
            }

            if ($rowItem) {
                $resolvedItemId = (int)$rowItem['id'];
                if (isset($seenItems[$resolvedItemId])) {
                    $errors[] = 'Product "' . $rowLabel . '" is selected more than once.';
                    continue;
                }
                $seenItems[$resolvedItemId] = true;
            } else {
                $newNameKey = $nameKey($rowName);
                if (isset($seenNewNames[$newNameKey])) {
                    $errors[] = 'Product "' . $rowLabel . '" is selected more than once.';
                    continue;
                }
                $seenNewNames[$newNameKey] = true;
            }

            $validated[] = [
                'item'      => $rowItem,
                'new_item'  => $rowItem === null,
                'item_name' => $rowItem ? (string)$rowItem['item_name'] : $rowName,
                'price'     => (float)$clean,
                'quantity'  => (float)$qtyRaw,
                'unit'      => $unit,
                'currency'  => $currency,
                'price_basis' => $priceBasis,
                'row_index' => $rowIdx,
            ];
        }

        if (!$errors) {
            foreach ($validated as &$v) {
                $upload = attachments_upload(posted_files('attachments', $v['row_index']), 'supplier_quotes', $attachmentExt, $maxAttachmentBytes);
                $v['attachment_files'] = $upload['files'];
                $v['attachment_path'] = null;
                foreach ($upload['errors'] as $uploadError) {
                    $errors[] = 'Attachment for "' . $v['item_name'] . '": ' . $uploadError;
                }
            }
            unset($v);
        }

        if (!$errors) {
            $mysqli->begin_transaction();
            try {
                $ins = $mysqli->prepare(
                    "INSERT INTO supplier_quotations
                        (rfq_id, inquiry_id, inquiry_item_id, supplier_id, supplier_name, item_name, specification,
                         quantity, unit, quoted_price, currency, price_basis, notes, technical_compliance, attachment_path, quoted_by, quoted_at)
                     VALUES (NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
                );
                if (!$ins) {
                    throw new RuntimeException('Could not prepare the quotation save.');
                }
                $itemIns = null;
                $newItemCount = 0;
                foreach ($validated as $v) {
                    if (!empty($v['new_item'])) {
                        if (!$itemIns) {
                            $itemIns = $mysqli->prepare(
                                "INSERT INTO inquiry_items
                                    (inquiry_id, item_name, specification, quantity, unit, required_make, required_origin)
                                 VALUES (?, ?, '', ?, ?, '', '')"
                            );
                            if (!$itemIns) {
                                throw new RuntimeException('Could not prepare the product line save.');
                            }
                        }
                        $itemIns->bind_param('isds', $inquiryId, $v['item_name'], $v['quantity'], $v['unit']);
                        if (!$itemIns->execute()) {
                            throw new RuntimeException('Could not add the product line: ' . $itemIns->error);
                        }
                        $quoteItemId   = (int)$itemIns->insert_id;
                        if ($quoteItemId <= 0) {
                            throw new RuntimeException('Could not determine the new product line.');
                        }
                        $quoteItemName = $v['item_name'];
                        $quoteSpec     = '';
                        $newItemCount++;
                    } else {
                        $rowItem       = $v['item'];
                        $quoteItemId   = (int)$rowItem['id'];
                        $quoteItemName = (string)$rowItem['item_name'];
                        $quoteSpec     = $rowItem['specification'];
                    }
                    $quoteQty = $v['quantity'];
                    $ins->bind_param(
                        'iisssdsdsssssi',
                        $inquiryId, $quoteItemId, $supplierName, $quoteItemName, $quoteSpec,
                        $quoteQty, $v['unit'], $v['price'], $v['currency'], $v['price_basis'], $notesValue, $technicalValue, $v['attachment_path'], $me['id']
                    );
                    if (!$ins->execute()) {
                        throw new RuntimeException('Could not save the quotation: ' . $ins->error);
                    }
                    attachments_link($mysqli, 'supplier_quote', (int)$ins->insert_id, $v['attachment_files'], (int)$me['id']);
                }
                $mysqli->commit();
            } catch (Throwable $e) {
                $mysqli->rollback();
                $errors[] = 'Could not save the quotations: ' . $e->getMessage();
            }
        }

        if (!$errors) {
            $mysqli->query("UPDATE inquiries SET new_quote_since_price = 1 WHERE id = " . $inquiryId);
            advance_inquiry_status($mysqli, $inquiryId, 'Staff Processing', (int)$me['id']);

            // Everyone on the inquiry (all assigned staff + admins) except whoever added it.
            notify_inquiry_activity($mysqli, $inquiryId, (int)$me['id'], 'supplier_quotation',
                ($me['name'] ?? 'Someone') . ' added a supplier quotation from ' . $supplierName . '.');

            $savedCount = count($validated);
            $message = $savedCount . ' supplier quotation' . ($savedCount === 1 ? '' : 's') . ' saved.';
            if ($newItemCount > 0) {
                $message .= ' ' . $newItemCount . ' new product line' . ($newItemCount === 1 ? '' : 's') . ' added to the inquiry.';
            }
            flash_set($message);
            header('Location: ' . $returnUrl);
            exit;
        }
    }

    if (isset($_POST['delete_quote_id'])) {
        $quoteId = (int)$_POST['delete_quote_id'];
        $cur = $mysqli->prepare("SELECT is_awarded, supplier_name FROM supplier_quotations WHERE id = ? AND inquiry_item_id = ?");
        $cur->bind_param('ii', $quoteId, $itemId);
        $cur->execute();
        $delQuote = $cur->get_result()->fetch_assoc();
        $del = $mysqli->prepare("DELETE FROM supplier_quotations WHERE id = ? AND inquiry_item_id = ?");
        $del->bind_param('ii', $quoteId, $itemId);
        $del->execute();
        if ($delQuote && (int)$delQuote['is_awarded'] === 1) {
            sync_item_admin_price($mysqli, $itemId);
        }
        attachments_forget($mysqli, 'supplier_quote', $quoteId);
        attachments_forget($mysqli, 'supplier_quote_admin', $quoteId);
        if ($del->affected_rows > 0) {
            notify_inquiry_activity($mysqli, $inquiryId, (int)$me['id'], 'supplier_quotation',
                ($me['name'] ?? 'Someone') . ' removed the supplier quotation from ' . (($delQuote['supplier_name'] ?? '') ?: 'a supplier') . '.');
        }
        flash_set($del->affected_rows > 0 ? 'Supplier quotation removed.' : 'That quotation no longer exists.');
        header('Location: ' . $returnUrl);
        exit;
    }

    if (isset($_POST['award_quote_id'])) {
        $quoteId = (int)$_POST['award_quote_id'];
        $clear   = ($_POST['award_action'] ?? '') === 'clear';

        $chk = $mysqli->prepare("SELECT id FROM supplier_quotations WHERE id = ? AND inquiry_item_id = ?");
        $chk->bind_param('ii', $quoteId, $itemId);
        $chk->execute();
        if (!$chk->get_result()->fetch_assoc()) {
            flash_set('That quotation no longer exists.', 'error');
        } else {
            award_supplier_quote($mysqli, $quoteId, $itemId, !$clear);
            sync_item_admin_price($mysqli, $itemId);
            flash_set($clear
                ? 'Supplier selection cleared. The lowest comparable quote will be suggested again.'
                : 'Supplier quotation selected. Costing and the customer quotation will use this price.');
        }
        header('Location: ' . $returnUrl);
        exit;
    }

    if (isset($_POST['save_quote'])) {
        $supplierName   = trim((string)($_POST['supplier_name'] ?? ''));
        $selectedItemId = (int)($_POST['inquiry_item_id'] ?? 0);
        $selectedItem   = $inquiryItemsById[$selectedItemId] ?? null;
        $priceRaw       = trim((string)($_POST['quoted_price'] ?? ''));
        $qtyRaw         = str_replace([',', ' ', "\u{00A0}"], '', trim((string)($_POST['quantity'] ?? '')));
        if ($qtyRaw === '' && $selectedItem) $qtyRaw = (string)$selectedItem['quantity'];
        $unitChoice     = trim((string)($_POST['unit'] ?? ''));
        $unit           = $unitChoice === '__other'
            ? trim((string)($_POST['unit_other'] ?? ''))
            : $unitChoice;
        $currency       = strtoupper(trim((string)($_POST['currency'] ?? '')));
        if ($currency === '') $currency = $item['inquiry_currency'] ?: 'USD';
        $priceBasis     = strtoupper(trim((string)($_POST['price_basis'] ?? '')));
        if ($priceBasis === '') $priceBasis = 'EXW';
        $notes          = trim((string)($_POST['notes'] ?? ''));
        $technicalNote  = trim((string)($_POST['technical_compliance'] ?? ''));

        if ($selectedItem === null) {
            $errors[] = 'Select a valid product.';
        }
        if ($supplierName === '') {
            $errors[] = 'Enter the supplier name.';
        }
        if ($unitChoice === '__other' && $unit === '') {
            $errors[] = 'Enter the custom unit.';
        } elseif ($unitChoice !== '__other' && $unitChoice !== '' && !in_array($unitChoice, $unitOptions, true)) {
            $errors[] = 'Select a valid unit.';
        }
        if ($unit !== '' && strlen($unit) > 30) {
            $errors[] = 'Unit must be 30 characters or fewer.';
        }
        if (!is_app_currency($currency)) {
            $errors[] = 'Select a supported currency: ' . implode(', ', app_currencies()) . '.';
        }
        if (!in_array($priceBasis, $priceBasisOptions, true)) {
            $errors[] = 'Select a valid price basis.';
        }

        $clean = str_replace([',', ' ', "\u{00A0}"], '', $priceRaw);
        if ($clean === '' || !is_numeric($clean) || (float)$clean <= 0) {
            $errors[] = 'Enter a quoted price greater than zero, digits only (no thousands separator).';
        }
        $price = (float)$clean;
        if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0) {
            $errors[] = 'Enter a quantity greater than zero.';
        }
        $quantity = (float)$qtyRaw;
        $notesValue = $notes !== '' ? $notes : null;
        $technicalValue = $technicalNote !== '' ? $technicalNote : null;

        $attachmentPath = null;
        $wasAwarded = false;
        if ($editId > 0) {
            $curAtt = $mysqli->prepare("SELECT attachment_path, is_awarded FROM supplier_quotations WHERE id = ? AND inquiry_item_id = ?");
            $curAtt->bind_param('ii', $editId, $itemId);
            $curAtt->execute();
            $curAttRow = $curAtt->get_result()->fetch_assoc();
            if (!$curAttRow) {
                $errors[] = 'That supplier quotation no longer exists.';
            } else {
                $attachmentPath = $curAttRow['attachment_path'];
                $wasAwarded = (int)$curAttRow['is_awarded'] === 1;
            }
        }

        if (!$errors) {
            $removals = posted_removals();
            $kept = $editId > 0 ? attachments_kept_count($mysqli, 'supplier_quote', $editId, $removals) : 0;
            $upload = attachments_upload(posted_files('attachment'), 'supplier_quotes', $attachmentExt, $maxAttachmentBytes, $kept);
            $errors = array_merge($errors, $upload['errors']);
        }

        if (!$errors) {
            if ($editId > 0) {
                $upd = $mysqli->prepare(
                    "UPDATE supplier_quotations
                        SET inquiry_item_id = ?, supplier_id = NULL, supplier_name = ?, item_name = ?, specification = ?, quantity = ?,
                            quoted_price = ?, unit = ?, currency = ?, price_basis = ?, notes = ?, technical_compliance = ?, attachment_path = ?, quoted_by = ?, quoted_at = NOW()
                      WHERE id = ? AND inquiry_item_id = ?"
                );
                $upd->bind_param(
                    'isssddssssssiii',
                    $selectedItemId, $supplierName, $selectedItem['item_name'], $selectedItem['specification'], $quantity,
                    $price, $unit, $currency, $priceBasis, $notesValue, $technicalValue, $attachmentPath, $me['id'], $editId, $itemId
                );
                $upd->execute();
                if ($selectedItemId !== $itemId && $upd->affected_rows > 0) {
                    $clearRfq = $mysqli->prepare("UPDATE supplier_quotations SET rfq_id = NULL WHERE id = ?");
                    $clearRfq->bind_param('i', $editId);
                    $clearRfq->execute();
                    if ($wasAwarded) {
                        award_supplier_quote($mysqli, $editId, $selectedItemId, true);
                        sync_item_admin_price($mysqli, $itemId);
                        sync_item_admin_price($mysqli, $selectedItemId);
                    }
                }
                attachments_remove($mysqli, 'supplier_quote', $editId, $removals);
                attachments_link($mysqli, 'supplier_quote', $editId, $upload['files'], (int)$me['id']);
                notify_inquiry_activity($mysqli, $inquiryId, (int)$me['id'], 'supplier_quotation',
                    ($me['name'] ?? 'Someone') . ' updated the supplier quotation from ' . $supplierName . ' for "' . $selectedItem['item_name'] . '".');
                flash_set('Supplier quotation updated for ' . $selectedItem['item_name'] . '.');
            } else {
                $ins = $mysqli->prepare(
                    "INSERT INTO supplier_quotations
                        (rfq_id, inquiry_id, inquiry_item_id, supplier_id, supplier_name, item_name, specification,
                         quantity, unit, quoted_price, currency, price_basis, notes, technical_compliance, attachment_path, quoted_by, quoted_at)
                     VALUES (NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
                );
                $ins->bind_param(
                    'iisssdsdsssssi',
                    $inquiryId, $selectedItemId, $supplierName, $selectedItem['item_name'], $selectedItem['specification'],
                    $quantity, $unit, $price, $currency, $priceBasis, $notesValue, $technicalValue, $attachmentPath, $me['id']
                );
                $ins->execute();
                attachments_link($mysqli, 'supplier_quote', (int)$ins->insert_id, $upload['files'], (int)$me['id']);

                advance_inquiry_status($mysqli, $inquiryId, 'Staff Processing', (int)$me['id']);

                notify_inquiry_activity($mysqli, $inquiryId, (int)$me['id'], 'supplier_quotation',
                    ($me['name'] ?? 'Someone') . ' added a supplier quotation from ' . $supplierName . ' for "' . $selectedItem['item_name'] . '".');

                flash_set('Supplier quotation saved for ' . $selectedItem['item_name'] . '.');
            }

            $mysqli->query("UPDATE inquiries SET new_quote_since_price = 1 WHERE id = " . $inquiryId);

            if (isset($_POST['save_and_add'])) {
                $redirect = APP_URL . '/supplier_quotes/record.php?inquiry_item_id=' . $selectedItemId
                    . ($returnTo !== '' ? '&return_to=' . urlencode($returnTo) : ($returnUrl !== $selfUrl ? '&return_url=' . urlencode($returnUrl) : ''))
                    . '&supplier_name=' . urlencode($supplierName);
            } elseif ($returnTo === 'inquiry') {
                $redirect = APP_URL . '/inquiries/view.php?id=' . $inquiryId . '#supplier-quotes';
            } elseif ($returnUrl !== $selfUrl) {
                $redirect = $returnUrl;
            } else {
                $redirect = APP_URL . '/supplier_quotes/record.php?inquiry_item_id=' . $selectedItemId;
            }
            header('Location: ' . $redirect);
            exit;
        }
    }
}

/* ── Load the quotation being edited, if any ───────────────────── */
$quotesStmt = $mysqli->prepare(
    "SELECT sq.*, COALESCE(s.name, sq.supplier_name) AS supplier_name, r.rfq_no
       FROM supplier_quotations sq
       LEFT JOIN suppliers s ON s.id = sq.supplier_id
       LEFT JOIN rfqs r ON r.id = sq.rfq_id
      WHERE sq.inquiry_item_id = ?
      ORDER BY sq.is_awarded DESC, sq.quoted_price ASC, sq.id DESC"
);
$quotesStmt->bind_param('i', $itemId);
$quotesStmt->execute();
$quotes = $quotesStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$editQuote = null;
if ($editId > 0) {
    foreach ($quotes as $q) {
        if ((int)$q['id'] === $editId) { $editQuote = $q; break; }
    }
    if (!$editQuote) $editId = 0;
}

$isPostedQuote    = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_quote']));
$postedUnitChoice = $isPostedQuote ? trim((string)($_POST['unit'] ?? '')) : '';

$selectedItemId = $editQuote ? (int)$editQuote['inquiry_item_id'] : $itemId;
if ($isPostedQuote) {
    $postedItemId = (int)($_POST['inquiry_item_id'] ?? 0);
    if (isset($inquiryItemsById[$postedItemId])) {
        $selectedItemId = $postedItemId;
    }
}

$form = $editQuote ?: [
    'supplier_name' => trim((string)($_GET['supplier_name'] ?? '')),
    'quoted_price'  => '',
    'quantity'      => $item['quantity'] ?? '',
    'unit'          => $item['unit'] ?? '',
    'currency'      => $item['inquiry_currency'] ?: 'USD',
    'price_basis'   => 'EXW',
    'notes'         => '',
    'technical_compliance' => '',
];
if ($isPostedQuote) {
    $form = [
        'supplier_name' => trim((string)($_POST['supplier_name'] ?? '')),
        'quoted_price'  => trim((string)($_POST['quoted_price'] ?? '')),
        'quantity'      => trim((string)($_POST['quantity'] ?? '')),
        'unit'          => $postedUnitChoice === '__other'
            ? trim((string)($_POST['unit_other'] ?? ''))
            : $postedUnitChoice,
        'currency'      => strtoupper(trim((string)($_POST['currency'] ?? ''))),
        'price_basis'   => strtoupper(trim((string)($_POST['price_basis'] ?? ''))),
        'notes'         => trim((string)($_POST['notes'] ?? '')),
        'technical_compliance' => trim((string)($_POST['technical_compliance'] ?? '')),
    ];
    if ($form['currency'] === '') $form['currency'] = $item['inquiry_currency'] ?: 'USD';
}
$f = function (string $key, string $fallback = '') use ($form): string {
    return (string)($form[$key] ?? $fallback);
};
$formCurrency = strtoupper($f('currency', $item['inquiry_currency'] ?: 'USD'));
if (!is_app_currency($formCurrency)) $formCurrency = 'USD';
$formPriceBasis = strtoupper($f('price_basis', 'EXW'));
if (!in_array($formPriceBasis, $priceBasisOptions, true)) $formPriceBasis = 'EXW';
$formUnit        = trim($f('unit', $item['unit'] ?? ''));
$formUnitKey     = $unitKey($formUnit);
$formUnitIsOther = ($isPostedQuote && $postedUnitChoice === '__other')
    || ($formUnit !== '' && !isset($unitLookup[$formUnitKey]));
$formUnitChoice  = $formUnitIsOther ? '__other' : ($unitLookup[$formUnitKey] ?? $formUnit);

?>

<div class="page-header">
    <div>
        <h1 class="page-title">Supplier Quotations</h1>
        <p class="page-subtitle">Select a product and record the supplier price. No RFQ is required.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $inquiryId ?>#supplier-quotes" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to Inquiry
        </a>
    </div>
</div>

<?php if ($inquiryClosed): ?>
    <div class="alert alert-error">This inquiry is <?= h(strtolower((string)$item['inquiry_status'])) ?>. Supplier quotations are read-only - reopen the inquiry to change them.</div>
<?php endif; ?>
<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<?php if (!$inquiryClosed && $editQuote): ?>
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><?= $editQuote ? 'Edit supplier quotation' : 'Add supplier quotation' ?></h3>
        <?php if ($editQuote): ?>
            <a class="btn btn-outline btn-sm" href="<?= APP_URL ?>/supplier_quotes/record.php?inquiry_item_id=<?= $itemId ?>">Cancel edit</a>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="save_quote" value="1">
            <?php if ($returnTo !== ''): ?>
                <input type="hidden" name="return_to" value="<?= h($returnTo) ?>">
            <?php elseif ($returnUrl !== $selfUrl): ?>
                <input type="hidden" name="return_url" value="<?= h($returnUrl) ?>">
            <?php endif; ?>
            <?php if ($editQuote): ?>
                <input type="hidden" name="edit_quote_id" value="<?= (int)$editQuote['id'] ?>">
            <?php endif; ?>

            <div class="form-grid quote-line-grid">
                <div class="field field-full">
                    <label>Supplier Name <span class="req">*</span></label>
                    <input type="text" name="supplier_name" value="<?= h($f('supplier_name')) ?>" placeholder="Type supplier name" maxlength="150" required>
                </div>
                <div class="field">
                    <label for="quoteProduct">Product <span class="req">*</span></label>
                    <select id="quoteProduct" name="inquiry_item_id" required>
                        <?php foreach ($inquiryItems as $ii):
                            $optionLabel = trim((string)$ii['item_name']);
                            $optionSpec = trim((string)($ii['specification'] ?? ''));
                            if ($optionSpec !== '') $optionLabel .= ' — ' . $optionSpec;
                            $optionUnit = trim((string)($ii['unit'] ?? ''));
                            $optionLabel .= ' (' . money((float)$ii['quantity']) . ($optionUnit !== '' ? ' ' . $optionUnit : '') . ')';
                        ?>
                            <option value="<?= (int)$ii['id'] ?>" data-unit="<?= h($optionUnit) ?>" data-qty="<?= h(qty_input_value($ii['quantity'])) ?>" <?= (int)$ii['id'] === (int)$selectedItemId ? 'selected' : '' ?>><?= h($optionLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="quoteQty">Quantity <span class="req">*</span></label>
                    <input id="quoteQty" type="number" name="quantity" value="<?= h(qty_input_value($f('quantity'))) ?>" step="any" min="0" required>
                </div>
                <div class="field">
                    <label>Unit Price <span class="req">*</span></label>
                    <input type="text" inputmode="decimal" name="quoted_price" value="<?= h($f('quoted_price')) ?>" placeholder="0.00" required>
                </div>
                <div class="field">
                    <label for="supplierUnit">Unit</label>
                    <select id="supplierUnit" name="unit">
                        <option value="">Select unit</option>
                        <?php foreach ($unitOptions as $u): ?>
                            <option value="<?= h($u) ?>" <?= $formUnitChoice === $u ? 'selected' : '' ?>><?= h($u) ?></option>
                        <?php endforeach; ?>
                        <option value="__other" <?= $formUnitChoice === '__other' ? 'selected' : '' ?>>Other</option>
                    </select>
                    <div id="supplierUnitOtherWrap" style="margin-top:8px;" <?= $formUnitIsOther ? '' : 'hidden' ?>>
                        <input id="supplierUnitOther" type="text" name="unit_other" value="<?= $formUnitIsOther ? h($formUnit) : '' ?>" placeholder="Type unit" maxlength="30" <?= $formUnitIsOther ? 'required' : '' ?>>
                    </div>
                </div>
                <div class="field">
                    <label>Currency <span class="req">*</span></label>
                    <select name="currency" required>
                        <?php foreach (app_currencies() as $cur): ?>
                            <option value="<?= h($cur) ?>" <?= $formCurrency === $cur ? 'selected' : '' ?>><?= h($cur) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label>Price Basis <span class="req">*</span></label>
                    <select name="price_basis" required>
                        <?php foreach ($priceBasisOptions as $basis): ?>
                            <option value="<?= h($basis) ?>" <?= $formPriceBasis === $basis ? 'selected' : '' ?>><?= h($basis) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label>Attachment</label>
                    <?= attachment_picker('attachment', '.pdf,.jpg,.jpeg,.png,.gif,.doc,.docx,.xls,.xlsx,.zip,.msg', $editQuote ? attachment_files($mysqli, 'supplier_quote', (int)$editQuote['id']) : []) ?>
                    <small class="text-muted">Optional. Up to 5 files, max 10 MB each.</small>
                </div>
                <div class="field" style="grid-column:1 / -1;">
                    <label>Note</label>
                    <textarea name="notes" rows="3" placeholder="Optional note about this quotation"><?= h($f('notes')) ?></textarea>
                </div>
                <div class="field" style="grid-column:1 / -1;">
                    <label>Technical Note</label>
                    <textarea name="technical_compliance" rows="3" placeholder="Technical compliance, standards, deviations, or remarks"><?= h($f('technical_compliance')) ?></textarea>
                </div>
            </div>

            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= $editQuote ? 'Save Changes' : 'Save Quotation' ?></button>
                <a class="btn btn-outline" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $inquiryId ?>#supplier-quotes">Done</a>
            </div>
        </form>
        <script>
        (function () {
            var product = document.getElementById('quoteProduct');
            var unit = document.getElementById('supplierUnit');
            var wrap = document.getElementById('supplierUnitOtherWrap');
            var other = document.getElementById('supplierUnitOther');
            var unitLookup = <?= json_encode($unitLookup, JSON_UNESCAPED_UNICODE) ?>;
            if (!unit || !wrap || !other) return;

            function unitKey(value) {
                return String(value || '').trim().toLowerCase().replace(/\.+$/, '');
            }

            function syncUnit(focus) {
                var isOther = unit.value === '__other';
                wrap.hidden = !isOther;
                other.required = isOther;
                if (isOther && focus) other.focus();
            }

            unit.addEventListener('change', function () { syncUnit(true); });

            if (product) {
                product.addEventListener('change', function () {
                    var option = product.options[product.selectedIndex];
                    var nextUnit = (option.getAttribute('data-unit') || '').trim();
                    var qty = document.getElementById('quoteQty');
                    if (qty) qty.value = option.getAttribute('data-qty') || '';
                    var key = unitKey(nextUnit);
                    if (nextUnit === '') {
                        unit.value = '';
                        other.value = '';
                    } else if (Object.prototype.hasOwnProperty.call(unitLookup, key)) {
                        unit.value = unitLookup[key];
                        other.value = '';
                    } else {
                        unit.value = '__other';
                        other.value = nextUnit;
                    }
                    syncUnit(false);
                });
            }
        })();
        </script>
    </div>
</div>
<?php endif; ?>

<?php if (!$inquiryClosed && !$editQuote):
    $isPostedQuotes = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_quotes']));
    $lineRows = [];
    if ($isPostedQuotes && is_array($_POST['products'] ?? null)) {
        foreach ($_POST['products'] as $r) {
            if (is_array($r)) $lineRows[] = $r;
        }
    }
    if (!$lineRows) {
        $defaultUnit = trim((string)($item['unit'] ?? ''));
        $defaultKey  = $unitKey($defaultUnit);
        $lineRows[] = [
            'inquiry_item_id' => $itemId,
            'quoted_price'    => '',
            'quantity'        => $item['quantity'] ?? '',
            'unit'            => $defaultUnit === '' ? '' : ($unitLookup[$defaultKey] ?? '__other'),
            'unit_other'      => isset($unitLookup[$defaultKey]) ? '' : $defaultUnit,
            'currency'        => $item['inquiry_currency'] ?: 'USD',
        ];
    }
    $multiSupplier = $isPostedQuotes ? trim((string)($_POST['supplier_name'] ?? '')) : trim((string)($_GET['supplier_name'] ?? ''));
    $lineCols = 'display:grid; grid-template-columns:minmax(0,1.9fr) minmax(0,0.6fr) minmax(0,0.9fr) minmax(0,0.8fr) minmax(0,0.7fr) minmax(0,0.7fr) minmax(0,1.5fr) 40px; gap:8px;';

    // One product row. $idx is a number, or "__IDX__" for the JS template.
    $renderLine = function ($idx, array $r) use ($inquiryItems, $unitOptions, $item, $lineCols, $priceBasisOptions): void {
        $rid     = (int)($r['inquiry_item_id'] ?? 0);
        $isNew   = $rid === 0;
        $unitSel = (string)($r['unit'] ?? '');
        $isOther = $unitSel === '__other';
        $cur     = strtoupper((string)($r['currency'] ?? '')) ?: ($item['inquiry_currency'] ?: 'USD');
        $basis   = strtoupper((string)($r['price_basis'] ?? '')) ?: 'EXW';
        $n       = 'products[' . $idx . ']';
        ?>
        <div class="quote-line" style="<?= $lineCols ?> align-items:start; margin-bottom:8px;">
            <div>
                <select name="<?= $n ?>[inquiry_item_id]" class="line-product" style="width:100%;">
                    <?php foreach ($inquiryItems as $ii):
                        $lbl  = trim((string)$ii['item_name']);
                        $spec = trim((string)($ii['specification'] ?? ''));
                        if ($spec !== '') $lbl .= ' — ' . $spec;
                        $u    = trim((string)($ii['unit'] ?? ''));
                        $lbl .= ' (' . money((float)$ii['quantity']) . ($u !== '' ? ' ' . $u : '') . ')';
                    ?>
                        <option value="<?= (int)$ii['id'] ?>" data-unit="<?= h($u) ?>" data-qty="<?= h(qty_input_value($ii['quantity'])) ?>" <?= (int)$ii['id'] === $rid ? 'selected' : '' ?>><?= h($lbl) ?></option>
                    <?php endforeach; ?>
                    <option value="0" data-unit="" data-qty="1" <?= $isNew ? 'selected' : '' ?>>+ New item (type name)</option>
                </select>
                <input type="text" name="<?= $n ?>[item_name]" class="line-new-name" maxlength="200" placeholder="New item name"
                       value="<?= $isNew ? h((string)($r['item_name'] ?? '')) : '' ?>" style="width:100%; margin-top:6px;" <?= $isNew ? 'required' : 'hidden' ?>>
            </div>
            <div>
                <input type="number" name="<?= $n ?>[quantity]" class="line-qty" step="any" min="0" placeholder="Qty" required
                       value="<?= h(qty_input_value($r['quantity'] ?? ($isNew ? '1' : ''))) ?>" style="width:100%;">
            </div>
            <div>
                <input type="text" inputmode="decimal" name="<?= $n ?>[quoted_price]" placeholder="0.00" required
                       value="<?= h((string)($r['quoted_price'] ?? '')) ?>" style="width:100%;">
            </div>
            <div>
                <select name="<?= $n ?>[unit]" class="line-unit" style="width:100%;">
                    <option value="">Select unit</option>
                    <?php foreach ($unitOptions as $u): ?>
                        <option value="<?= h($u) ?>" <?= $unitSel === $u ? 'selected' : '' ?>><?= h($u) ?></option>
                    <?php endforeach; ?>
                    <option value="__other" <?= $isOther ? 'selected' : '' ?>>Other</option>
                </select>
                <input type="text" name="<?= $n ?>[unit_other]" class="line-unit-other" maxlength="30" placeholder="Type unit"
                       value="<?= $isOther ? h((string)($r['unit_other'] ?? '')) : '' ?>" style="width:100%; margin-top:6px;" <?= $isOther ? 'required' : 'hidden' ?>>
            </div>
            <div>
                <select name="<?= $n ?>[currency]" style="width:100%;">
                    <?php foreach (app_currencies() as $c): ?>
                        <option value="<?= h($c) ?>" <?= $cur === $c ? 'selected' : '' ?>><?= h($c) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <select name="<?= $n ?>[price_basis]" style="width:100%;">
                    <?php foreach ($priceBasisOptions as $b): ?>
                        <option value="<?= h($b) ?>" <?= $basis === $b ? 'selected' : '' ?>><?= h($b) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <?= attachment_picker('attachments[' . $idx . ']', '.pdf,.jpg,.jpeg,.png,.gif,.doc,.docx,.xls,.xlsx,.zip,.msg') ?>
                <small class="text-muted" style="font-size:0.72rem; display:block;">Up to 5 files, 10 MB each</small>
            </div>
            <div>
                <button type="button" class="btn btn-outline btn-sm line-remove" title="Remove item">&times;</button>
            </div>
        </div>
        <?php
    };
?>
<div class="card">
    <div class="card-header">
        <h3 class="card-title">Add supplier quotation</h3>
    </div>
    <div class="card-body">
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="save_quotes" value="1">
            <?php if ($returnTo !== ''): ?>
                <input type="hidden" name="return_to" value="<?= h($returnTo) ?>">
            <?php elseif ($returnUrl !== $selfUrl): ?>
                <input type="hidden" name="return_url" value="<?= h($returnUrl) ?>">
            <?php endif; ?>
            <input type="hidden" name="inquiry_item_id" value="<?= $itemId ?>">

            <div class="form-grid">
                <div class="field field-full">
                    <label>Supplier Name <span class="req">*</span></label>
                    <input type="text" name="supplier_name" value="<?= h($multiSupplier) ?>" placeholder="Type supplier name" maxlength="150" required>
                </div>
            </div>

            <div style="<?= $lineCols ?> margin:4px 0 6px; font-weight:600; font-size:0.85rem;">
                <span>Product <span class="req">*</span></span>
                <span>Qty <span class="req">*</span></span>
                <span>Unit Price <span class="req">*</span></span>
                <span>Unit</span>
                <span>Currency <span class="req">*</span></span>
                <span>Basis <span class="req">*</span></span>
                <span>Attachment</span>
                <span></span>
            </div>
            <div id="quoteLines">
                <?php foreach (array_values($lineRows) as $i => $r) $renderLine($i, $r); ?>
            </div>
            <template id="quoteLineTemplate">
                <?php $renderLine('__IDX__', ['inquiry_item_id' => 0, 'currency' => $item['inquiry_currency'] ?: 'USD']); ?>
            </template>
            <button type="button" id="addQuoteLine" class="btn btn-outline btn-sm" style="margin-bottom:16px;">+ Add Item</button>

            <div class="form-grid">
                <div class="field" style="grid-column:1 / -1;">
                    <label>Note</label>
                    <textarea name="notes" rows="3" placeholder="Optional note about this quotation"><?= $isPostedQuotes ? h(trim((string)($_POST['notes'] ?? ''))) : '' ?></textarea>
                </div>
                <div class="field" style="grid-column:1 / -1;">
                    <label>Technical Note</label>
                    <textarea name="technical_compliance" rows="3" placeholder="Technical compliance, standards, deviations, or remarks"><?= $isPostedQuotes ? h(trim((string)($_POST['technical_compliance'] ?? ''))) : '' ?></textarea>
                </div>
            </div>

            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save Quotation</button>
                <a class="btn btn-outline" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $inquiryId ?>#supplier-quotes">Done</a>
            </div>
        </form>
        <script>
        (function () {
            var lines = document.getElementById('quoteLines');
            var tpl = document.getElementById('quoteLineTemplate');
            var addBtn = document.getElementById('addQuoteLine');
            var unitLookup = <?= json_encode($unitLookup, JSON_UNESCAPED_UNICODE) ?>;
            var next = lines.children.length;
            if (!lines || !tpl || !addBtn) return;

            function unitKey(v) { return String(v || '').trim().toLowerCase().replace(/\.+$/, ''); }
            function toggle(input, show) {
                input.hidden = !show;
                input.required = show;
                if (!show) input.value = '';
            }
            function refreshRemove() {
                var rows = lines.querySelectorAll('.quote-line');
                rows.forEach(function (r) { r.querySelector('.line-remove').disabled = rows.length === 1; });
            }

            addBtn.addEventListener('click', function () {
                lines.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__IDX__/g, String(next++)));
                refreshRemove();
                lines.lastElementChild.querySelector('.line-product').focus();
            });

            lines.addEventListener('click', function (e) {
                var btn = e.target.closest('.line-remove');
                if (!btn || btn.disabled) return;
                btn.closest('.quote-line').remove();
                refreshRemove();
            });

            lines.addEventListener('change', function (e) {
                var row = e.target.closest('.quote-line');
                if (!row) return;
                var unit = row.querySelector('.line-unit');
                var other = row.querySelector('.line-unit-other');
                if (e.target.classList.contains('line-product')) {
                    var isNew = e.target.value === '0';
                    toggle(row.querySelector('.line-new-name'), isNew);
                    var u = (e.target.options[e.target.selectedIndex].getAttribute('data-unit') || '').trim();
                    row.querySelector('.line-qty').value = e.target.options[e.target.selectedIndex].getAttribute('data-qty') || '';
                    var key = unitKey(u);
                    if (u === '') unit.value = '';
                    else if (Object.prototype.hasOwnProperty.call(unitLookup, key)) unit.value = unitLookup[key];
                    else unit.value = '__other';
                    toggle(other, unit.value === '__other');
                    if (unit.value === '__other') other.value = u;
                    if (isNew) row.querySelector('.line-new-name').focus();
                } else if (e.target === unit) {
                    toggle(other, unit.value === '__other');
                    if (unit.value === '__other') other.focus();
                }
            });

            refreshRemove();
        })();
        </script>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

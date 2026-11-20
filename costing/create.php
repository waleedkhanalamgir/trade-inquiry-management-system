<?php
$pageTitle = 'New Costing';
require_once __DIR__ . '/../includes/header.php';
require_can('costing_manage');

$errors = [];
$me = current_user();
$preselect = (int)($_GET['inquiry_id'] ?? (int)($_POST['inquiry_id'] ?? 0));

$scopeWhere = inquiry_scope($mysqli);
// An inquiry id in the URL/POST must not be a way into somebody else's work.
if ($preselect > 0 && !user_can_access_inquiry($mysqli, (int)$me['id'], $preselect)) {
    http_response_code(403);
    die('You do not have access to this inquiry.');
}
$inqStmt = $mysqli->prepare("SELECT i.id, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title
                              FROM inquiries i
                              WHERE i.status NOT IN ('Completed','Cancelled') AND ($scopeWhere)
                              ORDER BY i.created_at DESC");
$inqStmt->execute();
$inquiries = $inqStmt->get_result();

/*
 * Unit Rate used to be a blank box typed from memory, so the cost build-up
 * often had no relationship to the supplier price that was actually
 * recorded. When the chosen inquiry has exactly one product on record, that
 * product's selected supplier quote (awarded, else lowest comparable) is
 * carried in as a starting point and told apart from hand-typed figures.
 */
$prefillUnitRate = '';
$prefillCurrency = 'USD';
$prefillNote = null;
if ($preselect > 0) {
    $chosenByItem = inquiry_supplier_quotes($mysqli, $preselect);
    $withQuote = array_filter($chosenByItem, fn($g) => !empty($g['chosen']));
    if (count($withQuote) === 1) {
        $c = reset($withQuote)['chosen'];
        $prefillUnitRate = (float)$c['quoted_price'];
        $prefillCurrency = strtoupper((string)$c['currency']);
        $prefillNote = 'Prefilled from ' . ($c['supplier_name'] ?? 'the selected supplier') . "'s quote of "
            . money($prefillUnitRate) . ' ' . $prefillCurrency
            . (($c['price_basis'] ?? '') ? ' on ' . strtoupper((string)$c['price_basis']) : '')
            . '. Adjust freely - this can only be a starting point.';
    } elseif (count($withQuote) > 1) {
        $prefillNote = 'This inquiry has ' . count($withQuote) . ' products on record, each with its own supplier quote. '
            . 'One Unit Rate cannot represent all of them, so nothing was prefilled - '
            . 'the cost build-up here is a whole-inquiry figure.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $inquiryId     = (int)($_POST['inquiry_id'] ?? 0);
    $currency      = $_POST['currency'] ?? 'USD';

    $costFields = ['unit_rate', 'duties_taxes', 'freight_imp', 'freight_loc', 'clrng_chrg', 'oth_misc', 'esc_fact', 'roi'];
    $vals = [];
    foreach ($costFields as $f) {
        $raw = trim($_POST[$f] ?? '');
        if ($raw === '') $errors[] = ucwords(str_replace('_', ' ', $f)) . ' is required.';
        $vals[$f] = $raw !== '' ? (float)$raw : 0.0;
    }
    $notes = trim($_POST['notes'] ?? '');

    if ($inquiryId <= 0) $errors[] = 'Please select an inquiry.';
    if (!in_array($currency, ['USD','EUR','PKR','GBP','AED','SAR','CNY'], true)) $errors[] = 'Invalid currency.';

    if (empty($errors)) {
        $ocTotal   = $vals['duties_taxes'] + $vals['freight_imp'] + $vals['freight_loc'] + $vals['clrng_chrg'] + $vals['oth_misc'] + $vals['esc_fact'];
        $totalCost = $vals['unit_rate'] + $ocTotal;
        $ocUnitRatePercent = $ocTotal > 0 ? ($vals['unit_rate'] / $ocTotal * 100) : 0;
        $roiTcPercent      = $totalCost > 0 ? ($vals['roi'] / $totalCost * 100) : 0;
        $factor            = $vals['unit_rate'] > 0 ? (($totalCost + $vals['roi']) / $vals['unit_rate']) : 0;

        $check = $mysqli->prepare("SELECT id FROM costings WHERE inquiry_id = ?");
        $check->bind_param('i', $inquiryId);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();

        if ($existing) {
            $stmt = $mysqli->prepare("UPDATE costings SET
                currency = ?, unit_rate = ?, duties_taxes = ?, freight_imp = ?, freight_loc = ?,
                clrng_chrg = ?, oth_misc = ?, esc_fact = ?, roi = ?,
                total_cost = ?, oc_unit_rate_percent = ?, roi_tc_percent = ?, factor = ?,
                notes = ?, updated_at = NOW()
                WHERE id = ?");
            $stmt->bind_param('sddddddddddddsi',
                $currency, $vals['unit_rate'], $vals['duties_taxes'], $vals['freight_imp'], $vals['freight_loc'],
                $vals['clrng_chrg'], $vals['oth_misc'], $vals['esc_fact'], $vals['roi'],
                $totalCost, $ocUnitRatePercent, $roiTcPercent, $factor,
                $notes, $existing['id']);
            $stmt->execute();
            $savedId = $existing['id'];
        } else {
            $stmt = $mysqli->prepare("INSERT INTO costings
                (inquiry_id, currency, unit_rate, duties_taxes, freight_imp, freight_loc,
                 clrng_chrg, oth_misc, esc_fact, roi,
                 total_cost, oc_unit_rate_percent, roi_tc_percent, factor,
                 notes, created_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param('isddddddddddddsi',
                $inquiryId, $currency, $vals['unit_rate'], $vals['duties_taxes'], $vals['freight_imp'], $vals['freight_loc'],
                $vals['clrng_chrg'], $vals['oth_misc'], $vals['esc_fact'], $vals['roi'],
                $totalCost, $ocUnitRatePercent, $roiTcPercent, $factor,
                $notes, $_SESSION['user_id']);
            $stmt->execute();
            $savedId = $mysqli->insert_id;
        }

        flash_set('Costing saved.');
        header('Location: ' . APP_URL . '/costing/view.php?id=' . $savedId);
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">New Costing</h1>
        <p class="page-subtitle">Build up cost and selling price for an inquiry.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/costing/index.php" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post">
    <?= csrf_field() ?>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            Inquiry
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Select Inquiry <span class="req">*</span></label>
                <select name="inquiry_id" required onchange="if(this.value) window.location='<?= APP_URL ?>/costing/create.php?inquiry_id=' + this.value;">
                    <option value="">-- Select inquiry --</option>
                    <?php while ($iq = $inquiries->fetch_assoc()): ?>
                        <option value="<?= $iq['id'] ?>" <?= (($preselect === (int)$iq['id']) || ($preselect === 0 && (int)($_POST['inquiry_id'] ?? 0) === (int)$iq['id'])) ? 'selected' : '' ?>>
                            <?= h($iq['system_ref_no'] . ' - ' . $iq['inquiry_title']) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="field">
                <label>Currency <span class="req">*</span></label>
                <select name="currency" required>
                    <?php foreach (['USD','EUR','PKR','GBP','AED','SAR','CNY'] as $cur): ?>
                        <option value="<?= $cur ?>" <?= (($_POST['currency'] ?? $prefillCurrency) === $cur) ? 'selected' : '' ?>><?= $cur ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            Cost Details
        </h2>
        <div class="form-grid">
            <div class="field">
                <label>Unit Rate <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="unit_rate" value="<?= h($_POST['unit_rate'] ?? $prefillUnitRate) ?>" required>
                <?php if ($prefillNote): ?>
                    <p class="text-muted" style="font-size:0.78rem; margin:4px 0 0;"><?= h($prefillNote) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <h3 style="margin:16px 0 8px; font-size:0.9rem; color:var(--text-muted);">Other Costing (OC)</h3>
        <div class="form-grid">
            <div class="field">
                <label>Duties & Taxes <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="duties_taxes" value="<?= h($_POST['duties_taxes'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Freight-Imp <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="freight_imp" value="<?= h($_POST['freight_imp'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Freight-Loc <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="freight_loc" value="<?= h($_POST['freight_loc'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Clrng Chrg <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="clrng_chrg" value="<?= h($_POST['clrng_chrg'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Oth/Misc. <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="oth_misc" value="<?= h($_POST['oth_misc'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Esc. Fact. <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="esc_fact" value="<?= h($_POST['esc_fact'] ?? '') ?>" required>
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            ROI
        </h2>
        <div class="form-grid">
            <div class="field">
                <label>ROI <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="roi" value="<?= h($_POST['roi'] ?? '') ?>" required>
            </div>
        </div>
        <p class="text-muted" style="font-size:0.85rem;">Total Cost, OC/Unit Rate %, ROI/TC % and Factor are calculated automatically once saved.</p>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
            Notes
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Notes</label>
                <textarea name="notes" rows="4"><?= h($_POST['notes'] ?? '') ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Save Costing</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/costing/index.php">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

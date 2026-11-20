<?php
$pageTitle = 'Edit Costing';
require_once __DIR__ . '/../includes/header.php';
require_can('costing_manage');

$errors = [];
$me = current_user();
$id = (int)($_GET['id'] ?? 0);

$stmt = $mysqli->prepare("SELECT co.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title
                           FROM costings co
                           JOIN inquiries i ON i.id = co.inquiry_id
                           WHERE co.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$costing = $stmt->get_result()->fetch_assoc();
if (!$costing) { not_found('Costing'); }

// Staff may only open a costing that belongs to one of their own inquiries.
if (!can('inquiry_view_all') && !user_can_access_inquiry($mysqli, (int)$me['id'], (int)$costing['inquiry_id'])) {
    http_response_code(403);
    die('You do not have access to this costing.');
}

// Staff only ever see their OWN inquiries - there is no general pool to pick
// from.
$scopeWhere = inquiry_scope($mysqli);
$inqStmt = $mysqli->prepare("SELECT i.id, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title
                              FROM inquiries i
                              WHERE i.status NOT IN ('Completed','Cancelled') AND ($scopeWhere)
                              ORDER BY i.created_at DESC");
$inqStmt->execute();
$inquiries = $inqStmt->get_result();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $inquiryId = (int)($_POST['inquiry_id'] ?? 0);
    $currency  = $_POST['currency'] ?? 'USD';
    if ($inquiryId > 0 && !user_can_access_inquiry($mysqli, (int)$me['id'], $inquiryId)) {
        $errors[] = 'You do not have access to that inquiry.';
    }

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

        $upd = $mysqli->prepare("UPDATE costings SET
            inquiry_id = ?, currency = ?, unit_rate = ?, duties_taxes = ?, freight_imp = ?, freight_loc = ?,
            clrng_chrg = ?, oth_misc = ?, esc_fact = ?, roi = ?,
            total_cost = ?, oc_unit_rate_percent = ?, roi_tc_percent = ?, factor = ?,
            notes = ?, updated_at = NOW()
            WHERE id = ?");
        $upd->bind_param('isddddddddddddsi',
            $inquiryId, $currency, $vals['unit_rate'], $vals['duties_taxes'], $vals['freight_imp'], $vals['freight_loc'],
            $vals['clrng_chrg'], $vals['oth_misc'], $vals['esc_fact'], $vals['roi'],
            $totalCost, $ocUnitRatePercent, $roiTcPercent, $factor,
            $notes, $id);
        $upd->execute();

        flash_set('Costing updated.');
        header('Location: ' . APP_URL . '/costing/view.php?id=' . $id);
        exit;
    }
}

$val = function ($field) use ($costing) {
    $v = $_POST[$field] ?? $costing[$field];
    return h($v === null ? '' : $v);
};
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit Costing</h1>
        <p class="page-subtitle"><?= h($costing['system_ref_no'] . ' - ' . $costing['inquiry_title']) ?></p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/costing/view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to View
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
                <select name="inquiry_id" required>
                    <option value="">-- Select inquiry --</option>
                    <?php while ($iq = $inquiries->fetch_assoc()): ?>
                        <option value="<?= $iq['id'] ?>" <?= ((int)$costing['inquiry_id'] === (int)$iq['id']) ? 'selected' : '' ?>>
                            <?= h($iq['system_ref_no'] . ' - ' . $iq['inquiry_title']) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="field">
                <label>Currency <span class="req">*</span></label>
                <select name="currency" required>
                    <?php foreach (['USD','EUR','PKR','GBP','AED','SAR','CNY'] as $cur): ?>
                        <option value="<?= $cur ?>" <?= $val('currency') === $cur ? 'selected' : '' ?>><?= $cur ?></option>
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
                <input type="number" step="0.01" min="0" name="unit_rate" value="<?= $val('unit_rate') ?>" required>
            </div>
        </div>
        <h3 style="margin:16px 0 8px; font-size:0.9rem; color:var(--text-muted);">Other Costing (OC)</h3>
        <div class="form-grid">
            <div class="field">
                <label>Duties & Taxes <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="duties_taxes" value="<?= $val('duties_taxes') ?>" required>
            </div>
            <div class="field">
                <label>Freight-Imp <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="freight_imp" value="<?= $val('freight_imp') ?>" required>
            </div>
            <div class="field">
                <label>Freight-Loc <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="freight_loc" value="<?= $val('freight_loc') ?>" required>
            </div>
            <div class="field">
                <label>Clrng Chrg <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="clrng_chrg" value="<?= $val('clrng_chrg') ?>" required>
            </div>
            <div class="field">
                <label>Oth/Misc. <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="oth_misc" value="<?= $val('oth_misc') ?>" required>
            </div>
            <div class="field">
                <label>Esc. Fact. <span class="req">*</span></label>
                <input type="number" step="0.01" min="0" name="esc_fact" value="<?= $val('esc_fact') ?>" required>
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
                <input type="number" step="0.01" min="0" name="roi" value="<?= $val('roi') ?>" required>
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
                <textarea name="notes" rows="4"><?= $val('notes') ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Update Costing</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/costing/view.php?id=<?= $id ?>">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

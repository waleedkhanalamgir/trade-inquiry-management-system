<?php
$pageTitle = 'Costing Detail';
require_once __DIR__ . '/../includes/header.php';
require_can('costing_view');

$id = (int)($_GET['id'] ?? 0);
$me = current_user();
$canSeeCustomer = can('customer_identity');

$stmt = $mysqli->prepare("SELECT co.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.customer_id,
                           cu.name AS customer_name,
                           u.name AS created_name
                           FROM costings co
                           JOIN inquiries i ON i.id = co.inquiry_id
                           LEFT JOIN customers cu ON cu.id = i.customer_id
                           LEFT JOIN users u ON u.id = co.created_by
                           WHERE co.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$costing = $stmt->get_result()->fetch_assoc();
if (!$costing) { not_found('Costing'); }

// Row-level access: staff may only view costings linked to their own assigned inquiries.
if (!can('inquiry_view_all') && !user_can_access_inquiry($mysqli, $me['id'], (int)$costing['inquiry_id'])) {
    http_response_code(403);
    die('You do not have access to this costing.');
}

$currencySymbol = $costing['currency'];
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Costing Detail</h1>
        <p class="page-subtitle"><?= h($costing['system_ref_no'] . ' - ' . $costing['inquiry_title']) ?></p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $costing['inquiry_id'] ?>" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to Inquiry
        </a>
        <?php if (can('costing_manage')): ?>
            <a href="<?= APP_URL ?>/costing/edit.php?id=<?= $id ?>" class="btn btn-sm">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg> Edit
            </a>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="form-section">
        <h2 class="form-section-title">Inquiry Information</h2>
        <div class="form-grid">
            <div class="field">
                <label>Ref No.</label>
                <div><a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $costing['inquiry_id'] ?>"><?= h($costing['system_ref_no']) ?></a></div>
            </div>
            <div class="field">
                <label>Title</label>
                <div><?= h($costing['inquiry_title']) ?></div>
            </div>
            <?php if ($canSeeCustomer): ?>
            <div class="field">
                <label>Customer</label>
                <div><?= h($costing['customer_name'] ?? '-') ?></div>
            </div>
            <?php endif; ?>
            <div class="field">
                <label>Currency</label>
                <div><?= h($currencySymbol) ?></div>
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">Cost Breakdown</h2>
        <div class="form-grid">
            <div class="field">
                <label>Unit Rate</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['unit_rate']) ?></div>
            </div>
        </div>
        <h3 style="margin:16px 0 8px; font-size:0.9rem; color:var(--text-muted);">Other Costing (OC)</h3>
        <div class="form-grid">
            <div class="field">
                <label>Duties & Taxes</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['duties_taxes']) ?></div>
            </div>
            <div class="field">
                <label>Freight-Imp</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['freight_imp']) ?></div>
            </div>
            <div class="field">
                <label>Freight-Loc</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['freight_loc']) ?></div>
            </div>
            <div class="field">
                <label>Clrng Chrg</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['clrng_chrg']) ?></div>
            </div>
            <div class="field">
                <label>Oth/Misc.</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['oth_misc']) ?></div>
            </div>
            <div class="field">
                <label>Esc. Fact.</label>
                <div><?= h($costing['currency']) ?> <?= money($costing['esc_fact']) ?></div>
            </div>
        </div>
    </div>

    <div class="costing-summary" style="border:1px solid var(--border-color); border-radius:8px; padding:20px; margin:20px 0;">
        <div style="display:flex; flex-direction:column; gap:12px;">
            <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                <span style="font-weight:600; color:var(--text-secondary);">Total Cost (TC)</span>
                <span style="font-size:1.15rem; font-weight:700;"><?= money($costing['total_cost']) ?> <?= h($currencySymbol) ?></span>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                <span style="font-weight:600; color:var(--text-secondary);">OC/Unit Rate</span>
                <span style="font-size:1.1rem; font-weight:600;"><?= number_format((float)$costing['oc_unit_rate_percent'], 2) ?>%</span>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                <span style="font-weight:600; color:var(--text-secondary);">ROI</span>
                <span style="font-size:1.1rem; font-weight:600;"><?= money($costing['roi']) ?> <?= h($currencySymbol) ?></span>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                <span style="font-weight:600; color:var(--text-secondary);">ROI/TC</span>
                <span style="font-size:1.1rem; font-weight:600;"><?= number_format((float)$costing['roi_tc_percent'], 2) ?>%</span>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <span style="font-weight:700; color:var(--text-primary); font-size:1.1rem;">Factor</span>
                <span style="font-size:1.3rem; font-weight:800; color:var(--success);"><?= number_format((float)$costing['factor'], 2) ?></span>
            </div>
        </div>
    </div>

    <?php if ($costing['notes']): ?>
    <div class="form-section">
        <h2 class="form-section-title">Notes</h2>
        <div style="white-space:pre-wrap;"><?= nl2br(h($costing['notes'])) ?></div>
    </div>
    <?php endif; ?>

    <div class="form-section">
        <div class="form-grid">
            <div class="field">
                <label>Created By</label>
                <div><?= h($costing['created_name'] ?? '-') ?></div>
            </div>
            <div class="field">
                <label>Created At</label>
                <div><?= h(date('d M Y H:i', strtotime($costing['created_at']))) ?></div>
            </div>
            <div class="field">
                <label>Updated At</label>
                <div><?= h(date('d M Y H:i', strtotime($costing['updated_at']))) ?></div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

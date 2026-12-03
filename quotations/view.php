<?php
$pageTitle = 'Quotation';
require_once __DIR__ . '/../includes/header.php';
require_can('quotes_view');

$me = current_user();
$id = (int)($_GET['id'] ?? 0);
$canSeeCustomer = can('customer_identity');

$stmt = $mysqli->prepare("SELECT q.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.assigned_to AS inquiry_assigned_to, i.status AS inquiry_status, i.cancel_reason AS inquiry_cancel_reason, c.name AS customer_name, u.name AS created_name
                          FROM customer_quotations q
                          LEFT JOIN inquiries i ON i.id = q.inquiry_id
                          LEFT JOIN customers c ON c.id = q.customer_id
                          LEFT JOIN users u ON u.id = q.created_by
                          WHERE q.id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$q = $stmt->get_result()->fetch_assoc();
if (!$q) { not_found('Quotation'); }

// Row-level access: staff may only view quotations linked to their own assigned inquiries.
if (!can('inquiry_view_all') && !user_can_access_inquiry($mysqli, $me['id'], (int)$q['inquiry_id'])) {
    http_response_code(403);
    die('You do not have access to this quotation.');
}

$itemStmt = $mysqli->prepare("SELECT * FROM quotation_items WHERE quotation_id = ? ORDER BY id ASC");
$itemStmt->bind_param('i', $id);
$itemStmt->execute();
$items = $itemStmt->get_result();

// A PDF-based offer has no line items - the document itself is the quotation.
$hasPdf = !empty($q['attachment_path']);
$pdfUrl = $hasPdf
    ? APP_URL . '/download.php?kind=quotation&quote_id=' . $id . '&file=' . urlencode(basename($q['attachment_path'])) . '&inline=1'
    : '';
$pdfDownloadUrl = $hasPdf
    ? APP_URL . '/download.php?kind=quotation&quote_id=' . $id . '&file=' . urlencode(basename($q['attachment_path']))
    : '';

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!can('quotes_manage')) { http_response_code(403); die('Not authorized.'); }

    // Close (stop working on) the linked inquiry, with the reason recorded.
    // Closing cancels the inquiry, which only an admin may do.
    if (isset($_POST['close_inquiry']) && can('inquiry_cancel')) {
        $reason = trim((string)($_POST['close_reason'] ?? ''));
        $inqId  = (int)$q['inquiry_id'];
        $inqStatus = (string)($q['inquiry_status'] ?? '');
        if ($reason === '') {
            $errors[] = 'Please write why work on this inquiry is stopping.';
        } elseif ($inqId <= 0 || in_array($inqStatus, ['Completed', 'Cancelled'], true)) {
            $errors[] = 'This inquiry is already closed.';
        } else {
            $stmt = $mysqli->prepare("UPDATE inquiries SET cancel_reason = ?, status = 'Cancelled' WHERE id = ?");
            $stmt->bind_param('si', $reason, $inqId);
            $stmt->execute();
            log_status_change($mysqli, $inqId, $inqStatus, 'Cancelled', $me['id']);
            $closeVars = [
                'system_ref_no' => $q['system_ref_no'],
                'cancel_reason' => $reason,
            ];
            $assignedTo = (int)($q['inquiry_assigned_to'] ?? 0);
            if ($assignedTo > 0 && $assignedTo !== (int)$me['id']) {
                notify_user($mysqli, $assignedTo, $inqId, 'cancelled', $closeVars);
            }
            notify_roles($mysqli, 'inquiry_view_all', $inqId, 'cancelled', $closeVars);
            flash_set('Inquiry ' . $q['system_ref_no'] . ' closed. Reason: ' . $reason);
            header('Location: ' . APP_URL . '/quotations/view.php?id=' . $id);
            exit;
        }
    }

    if (isset($_POST['mark_dispatched'])) {
        if (in_array($q['status'], ['Draft', 'Sent'], true)) {
            $tracking = trim($_POST['courier_tracking_number'] ?? '');
            $courier  = trim($_POST['courier_name'] ?? '');
            if ($courier === '') $errors[] = 'Please enter the courier service (e.g. TCS).';
            if ($tracking === '') $errors[] = 'Please enter the courier tracking number.';

            $slipPath = $q['courier_slip_path'];

            if (empty($errors)) {
                $up = $mysqli->prepare("UPDATE customer_quotations SET status = 'Dispatched',
                    courier_name = ?, courier_tracking_number = ?, courier_slip_path = ?, dispatched_at = NOW() WHERE id = ?");
                $up->bind_param('sssi', $courier, $tracking, $slipPath, $id);
                $up->execute();

                // Dispatching the offer completes the inquiry: the offer is
                // recorded as submitted (with the courier details) and the
                // inquiry is closed as Completed in the same step.
                $inq = (int)$q['inquiry_id'] ? $mysqli->query("SELECT status, receiving_date FROM inquiries WHERE id = " . (int)$q['inquiry_id'])->fetch_assoc() : null;
                $inqStatus = $inq['status'] ?? '';
                $inquiryCompleted = false;
                if ($inq && !in_array($inqStatus, ['Completed', 'Cancelled'], true)) {
                    $now = date('Y-m-d H:i:s');
                    $wm  = calculate_working_minutes($inq['receiving_date'] . ' 09:00:00', $now);
                    $stmt = $mysqli->prepare("UPDATE inquiries SET offer_submission_status='Submitted', offer_submitted_at=COALESCE(offer_submitted_at, ?),
                        delivery_method='Courier', courier_name=?, courier_tracking_number=?, courier_slip_path=?,
                        completion_date=?, completed_by=?, completed_working_minutes=?, status='Completed' WHERE id=?");
                    $stmt->bind_param('sssssiii', $now, $courier, $tracking, $slipPath, $now, $me['id'], $wm, $q['inquiry_id']);
                    $stmt->execute();
                    log_status_change($mysqli, (int)$q['inquiry_id'], $inqStatus, 'Completed', $me['id']);
                    $inquiryCompleted = true;
                }

                $dispatchNotifyVars = [
                    'user_name'      => $me['name'],
                    'quotation_no'   => $q['quotation_no'],
                    'system_ref_no'  => $q['system_ref_no'],
                    'tracking_number'=> $tracking,
                    'inquiry_title'  => $q['inquiry_title'],
                ];
                // Only the staff member assigned to this inquiry, plus admins -
                // not every staff account in the system.
                $assignedTo = (int)($q['inquiry_assigned_to'] ?? 0);
                if ($assignedTo > 0 && $assignedTo !== (int)$me['id']) {
                    notify_user($mysqli, $assignedTo, (int)$q['inquiry_id'], 'dispatched', $dispatchNotifyVars);
                }
                notify_roles($mysqli, 'inquiry_view_all', (int)$q['inquiry_id'], 'dispatched', $dispatchNotifyVars);
                if ($inquiryCompleted) {
                    if ($assignedTo > 0) {
                        notify_user($mysqli, $assignedTo, (int)$q['inquiry_id'], 'completed', [
                            'system_ref_no'   => $q['system_ref_no'],
                            'inquiry_title'   => $q['inquiry_title'],
                            'working_minutes' => format_minutes_as_hours($wm),
                        ]);
                    }
                    notify_admins($mysqli, (int)$q['inquiry_id'], 'completed', [
                        'system_ref_no'   => $q['system_ref_no'],
                        'inquiry_title'   => $q['inquiry_title'],
                        'working_minutes' => format_minutes_as_hours($wm),
                    ], (int)$me['id']);
                }

                flash_set($inquiryCompleted
                    ? 'Quotation dispatched. Courier tracking recorded and inquiry ' . $q['system_ref_no'] . ' marked as Completed.'
                    : 'Quotation dispatched. Courier tracking and slip recorded.');
                header('Location: ' . APP_URL . '/quotations/view.php?id=' . $id);
                exit;
            }
        }
    }

}

$slug = strtolower(str_replace(' ', '-', $q['status']));
?>
<div class="view-wrapper">
    <div class="view-header">
        <div class="header-main">
            <div class="title-badge-group">
                <span class="ref-tag"><?= h($q['quotation_no']) ?></span>
                <span class="status-pill status-<?= $slug ?>"><?= h($q['status']) ?></span>
            </div>
            <h1 class="view-title">Customer Quotation — <?= h($q['inquiry_title'] ?: 'Rev ' . (int)$q['revision_no']) ?></h1>
        </div>
<?php $inqClosed = in_array((string)$q['inquiry_status'], ['Completed', 'Cancelled'], true); ?>
        <div class="header-quick-actions" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            <a href="<?= APP_URL ?>/quotations/index.php" class="btn btn-outline btn-sm">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
            </a>
            <?php if ($hasPdf): ?>
                <a href="<?= h($pdfDownloadUrl) ?>" class="btn btn-outline btn-sm">&#11015; Download PDF</a>
            <?php endif; ?>
            <?php if (can('quotes_manage') && in_array($q['status'], ['Draft', 'Sent'], true) && !$hasPdf): ?>
                <a class="btn btn-outline btn-sm" href="<?= APP_URL ?>/quotations/edit.php?id=<?= $id ?>">&#9998; Edit Quotation</a>
            <?php endif; ?>
            <?php if (can('quotes_manage') && in_array($q['status'], ['Draft', 'Sent'], true) && !$hasPdf): ?>
                <form method="post" action="<?= APP_URL ?>/quotations/revision.php" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <button class="btn btn-outline btn-sm" type="submit">New Revision</button>
                </form>
            <?php endif; ?>
            <?php if ((int)$q['inquiry_id'] > 0): ?>
            <details class="more-actions"<?= isset($_POST['close_inquiry']) ? ' open' : '' ?>>
                <summary class="btn btn-outline btn-sm">Inquiry &#9662;</summary>
                <div class="more-actions-panel actions-stack">
                    <a class="btn btn-outline btn-block" href="<?= APP_URL ?>/inquiries/view.php?id=<?= (int)$q['inquiry_id'] ?>">Open Inquiry</a>
                    <?php if (can('inquiry_edit') && !$inqClosed): ?>
                        <a class="btn btn-outline btn-block" href="<?= APP_URL ?>/inquiries/edit.php?id=<?= (int)$q['inquiry_id'] ?>">Edit Inquiry</a>
                    <?php endif; ?>
                    <?php if (can('inquiry_cancel') && !$inqClosed): ?>
                        <form method="post" onsubmit="return confirm('Close this inquiry? Work on it will stop.');" style="margin:0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="close_inquiry" value="1">
                            <label for="closeReason" style="font-size:0.85rem;">Close inquiry &mdash; reason for stopping work *</label>
                            <textarea id="closeReason" name="close_reason" rows="3" required placeholder="e.g. Customer cancelled the requirement, price not competitive, supplier unavailable..."><?= h($_POST['close_reason'] ?? '') ?></textarea>
                            <button class="btn btn-danger btn-block" type="submit" style="margin-top:8px;">Close Inquiry</button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
            <?php endif; ?>
        </div>
    </div>

    <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

    <?php if ($q['inquiry_status'] === 'Cancelled'): ?>
        <div class="alert alert-error">
            Inquiry <?= h($q['system_ref_no']) ?> is closed.
            <?php if (trim((string)$q['inquiry_cancel_reason']) !== ''): ?>
                <strong>Reason:</strong> <?= nl2br(h($q['inquiry_cancel_reason'])) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (can('quotes_manage') && in_array($q['status'], ['Draft', 'Sent'], true)): ?>
        <div class="card next-step-card" style="margin-bottom:16px;">
            <div class="card-body" style="display:flex; gap:16px; align-items:center; flex-wrap:wrap;">
                <div style="flex:1; min-width:220px;">
                    <div class="text-muted" style="font-size:0.72rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase;">Next step</div>
                    <strong style="font-size:1.05rem;">Dispatch the quotation</strong>
                    <div class="text-muted" style="font-size:0.88rem;">Enter the courier service and tracking number. Dispatching completes the inquiry.</div>
                </div>
                <form method="post" enctype="multipart/form-data" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="mark_dispatched" value="1">
                    <input type="text" name="courier_name" list="courierList" placeholder="Courier service * (e.g. TCS)" maxlength="100" style="min-width:200px;"
                           value="<?= h($_POST['courier_name'] ?? $q['courier_name'] ?? '') ?>" required>
                    <datalist id="courierList">
                        <?php foreach (['TCS', 'Leopards Courier', 'M&P', 'Trax', 'PostEx', 'Call Courier', 'BlueEx', 'Pakistan Post', 'DHL', 'FedEx', 'UPS', 'Aramex', 'By Hand', 'Email'] as $cn): ?>
                            <option value="<?= h($cn) ?>">
                        <?php endforeach; ?>
                    </datalist>
                    <input type="text" name="courier_tracking_number" placeholder="Courier tracking number *" style="min-width:240px;"
                           value="<?= h($_POST['courier_tracking_number'] ?? $q['courier_tracking_number'] ?? '') ?>" required>
                    <button class="btn btn-primary next-step-btn" type="submit" style="font-size:1rem; padding:10px 22px;">Mark Dispatched &rarr;</button>
                </form>
            </div>
        </div>
    <?php elseif ($q['dispatched_at']): ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-body" style="display:flex; gap:28px; flex-wrap:wrap;">
                <div><span class="text-muted">Dispatched:</span> <strong><?= h($q['dispatched_at']) ?></strong></div>
                <div><span class="text-muted">Courier:</span> <strong><?= h(($q['courier_name'] ?? '') ?: '-') ?></strong></div>
                <div><span class="text-muted">Courier Tracking:</span> <strong><?= h($q['courier_tracking_number'] ?: '-') ?></strong></div>
                <?php if ($q['courier_slip_path']): ?>
                    <div><a href="<?= APP_URL ?>/download.php?kind=slip&inquiry_id=<?= (int)$q['inquiry_id'] ?>&file=<?= urlencode(basename($q['courier_slip_path'])) ?>">Download Courier Slip</a></div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="detail-layout" style="grid-template-columns:minmax(0,1fr);">

        <div class="detail-main">
            <div class="card tabbed-card">
                <div class="detail-section-heading">
                    <div class="grid-details">
                        <div class="detail-item">
                            <span class="d-label">Inquiry</span>
                            <span class="d-val"><a href="<?= APP_URL ?>/inquiries/view.php?id=<?= (int)$q['inquiry_id'] ?>"><?= h($q['system_ref_no'] ?: '-') ?> — <?= h($q['inquiry_title'] ?: '') ?></a></span>
                        </div>
                        <?php if ($canSeeCustomer): ?>
                        <div class="detail-item">
                            <span class="d-label">Customer</span>
                            <span class="d-val"><?= h($q['customer_name'] ?: '-') ?></span>
                        </div>
                        <?php endif; ?>
                        <div class="detail-item">
                            <span class="d-label">Revision</span>
                            <span class="d-val"><?= h((string)(int)$q['revision_no']) ?></span>
                        </div>
                        <div class="detail-item">
                            <span class="d-label">Offer Format</span>
                            <span class="d-val"><?= $hasPdf ? 'Uploaded PDF' : 'Built in system' ?></span>
                        </div>
                        <div class="detail-item">
                            <span class="d-label">Quote Date</span>
                            <span class="d-val"><?= h($q['quote_date']) ?></span>
                        </div>
                        <div class="detail-item">
                            <span class="d-label">Valid Until</span>
                            <span class="d-val"><?= h($q['validity_until'] ?: '-') ?></span>
                        </div>
                        <div class="detail-item">
                            <span class="d-label">Currency</span>
                            <span class="d-val"><?= h($q['currency']) ?></span>
                        </div>
                        <div class="detail-item">
                            <span class="d-label">Total Amount</span>
                            <span class="d-val"><strong><?= h($q['currency']) ?> <?= h(money($q['total_amount'])) ?></strong></span>
                        </div>
                        <div class="detail-item">
                            <span class="d-label">Created By</span>
                            <span class="d-val"><?= h($q['created_name'] ?: '-') ?></span>
                        </div>
                        <div class="detail-item detail-span">
                            <span class="d-label">Delivery Terms</span>
                            <span class="d-val"><?= h($q['delivery_terms'] ?: '-') ?></span>
                        </div>
                        <div class="detail-item detail-span">
                            <span class="d-label">Payment Terms</span>
                            <span class="d-val"><?= h($q['payment_terms'] ?: '-') ?></span>
                        </div>
                        <?php if ($q['dispatched_at']): ?>
                            <div class="detail-item">
                                <span class="d-label">Dispatched At</span>
                                <span class="d-val"><?= h(date('d M Y, H:i', strtotime($q['dispatched_at']))) ?></span>
                            </div>
                            <div class="detail-item">
                                <span class="d-label">Courier Service</span>
                                <span class="d-val"><?= h(($q['courier_name'] ?? '') ?: '-') ?></span>
                            </div>
                            <div class="detail-item detail-span">
                                <span class="d-label">Courier Tracking No.</span>
                                <span class="d-val"><?= h($q['courier_tracking_number'] ?: '-') ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <hr class="divider">

                <?php if ($hasPdf): ?>
                    <h2 class="form-section-title">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        Quotation PDF
                    </h2>
                    <div class="alert">
                        This offer was submitted as an uploaded PDF. The document below is the customer quotation.
                    </div>
                    <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
                        <a class="btn btn-primary btn-sm" href="<?= h($pdfUrl) ?>" target="_blank" rel="noopener">View PDF</a>
                        <a class="btn btn-outline btn-sm" href="<?= h($pdfDownloadUrl) ?>">Download PDF</a>
                    </div>
                    <?php $qFiles = attachment_files($mysqli, 'quotation', $id); if (count($qFiles) > 1): ?>
                        <div class="attach-pills" style="margin-bottom:12px;">
                            <?php foreach ($qFiles as $qf): ?>
                                <a href="<?= h($qf['url']) ?>" class="file-pill"><?= h($qf['name']) ?></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <iframe src="<?= h($pdfUrl) ?>" title="Customer quotation PDF" style="width:100%; height:640px; border:1px solid var(--border); border-radius:6px;"></iframe>
                <?php else: ?>
                <h2 class="form-section-title">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
                    Quotation Items
                </h2>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Item</th>
                                <th>Specification</th>
                                <th class="text-right">Qty</th>
                                <th>Unit</th>
                                <th>Make</th>
                                <th>Origin</th>
                                <th class="text-right">Unit Price</th>
                                <th class="text-right">Amount</th>
                                <th class="text-right">Cost</th>
                                <th class="text-right">Margin</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($items->num_rows === 0): ?>
                                <tr><td colspan="11">No line items.</td></tr>
                            <?php endif; ?>
                            <?php $rowNo = 0; while ($li = $items->fetch_assoc()): $rowNo++; ?>
                                <tr>
                                    <td class="text-muted"><?= $rowNo ?></td>
                                    <td><?= h($li['item_name']) ?></td>
                                    <td><?= h($li['specification'] ?: '-') ?></td>
                                    <td class="text-right text-nowrap"><?= h((string)(float)$li['quantity']) ?></td>
                                    <td><?= h($li['unit'] ?: '-') ?></td>
                                    <td><?= h($li['make'] ?: '-') ?></td>
                                    <td><?= h($li['origin'] ?: '-') ?></td>
                                    <td class="text-right text-nowrap"><?= h($q['currency']) ?> <?= h(money($li['unit_price'])) ?></td>
                                    <td class="text-right text-nowrap"><?= h($q['currency']) ?> <?= h(money($li['amount'])) ?></td>
                                    <td class="text-right text-nowrap">
                                        <?php if ($li['cost_price'] !== null && $li['cost_price'] !== ''):
                                            $costSrc = $li['cost_basis'] ?: ''; ?>
                                            <?= h($li['cost_currency'] ?: $q['currency']) ?> <?= h(money($li['cost_price'])) ?>
                                            <?php if ($costSrc): ?><span class="text-muted" style="font-size:0.75rem;"><?= h($costSrc) ?></span><?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right text-nowrap">
                                        <?php if ($li['margin_amount'] !== null): ?>
                                            <span class="<?= (float)$li['margin_amount'] < 0 ? 'text-danger' : 'text-success' ?>">
                                                <?= h($q['currency']) ?> <?= h(money($li['margin_amount'])) ?>
                                                <?= $li['margin_percent'] !== null ? '(' . h(rtrim(rtrim(number_format((float)$li['margin_percent'], 2, '.', ''), '0'), '.')) . '%)' : '' ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                            <tr style="border-top:2px solid var(--border);">
                                <td colspan="10" class="text-right"><strong>Total</strong></td>
                                <td class="text-right text-nowrap"><strong><?= h($q['currency']) ?> <?= h(money($q['total_amount'])) ?></strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>
<style>
    .more-actions { position:relative; }
    .more-actions > summary { list-style:none; cursor:pointer; }
    .more-actions > summary::-webkit-details-marker { display:none; }
    .more-actions-panel { position:absolute; right:0; top:calc(100% + 6px); z-index:50; width:320px;
        background:var(--surface-card); border:1px solid var(--border); border-radius:10px; padding:12px; box-shadow:0 10px 30px rgba(0,0,0,0.15); }
    .more-actions-panel textarea { width:100%; }
    @media (max-width: 600px) { .more-actions-panel { position:fixed; left:16px; right:16px; width:auto; top:120px; } }
</style>
<script>
document.addEventListener('click', function (e) {
    document.querySelectorAll('details.more-actions[open]').forEach(function (d) {
        if (!d.contains(e.target)) d.removeAttribute('open');
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
<?php
$pageTitle = 'Dashboard';
require_once __DIR__ . '/includes/header.php';

$me = current_user();
$scopeWhere = inquiry_scope($mysqli);
$openWhere = "status NOT IN ('Completed','Cancelled','Not Completed by user')";

// Detect whether the client-flow migration has been applied.
$migrationNeeded = false;
$colRes = $mysqli->query("SELECT 1 FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inquiries' AND COLUMN_NAME = 'authorized_price'");
$migrationNeeded = !$colRes || $colRes->num_rows === 0;

$totalOpen = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND status NOT IN ('Completed','Cancelled','Not Completed by user')")->fetch_assoc()['c'];
$totalCompleted = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND status = 'Completed'")->fetch_assoc()['c'];
$totalInquiries = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere")->fetch_assoc()['c'];
$pendingPricing = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND status = 'Price Awaiting'")->fetch_assoc()['c'];
$staffProcessing = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND status = 'Staff Processing'")->fetch_assoc()['c'];
$dueSoon = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND status NOT IN ('Completed','Cancelled','Not Completed by user') AND closing_date IS NOT NULL AND closing_date > NOW() AND closing_date <= DATE_ADD(NOW(), INTERVAL 72 HOUR)")->fetch_assoc()['c'];
$overdue = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND status NOT IN ('Completed','Cancelled','Not Completed by user') AND closing_date IS NOT NULL AND closing_date < NOW()")->fetch_assoc()['c'];
$notCompleted = can('inquiry_view_all')
    ? (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND i.status = 'Not Completed by user'")->fetch_assoc()['c']
    : 0;
$closedValue = [];
if (!$migrationNeeded) {
    $closedValue = money_totals_map($mysqli->query("SELECT 1 AS k, i.currency AS cur, SUM(COALESCE(authorized_price, sales_value)) AS amt FROM inquiries i WHERE $scopeWhere AND status = 'Completed' GROUP BY i.currency"))[1] ?? [];
}

// Staff requests to cancel, waiting for an admin decision.
$cancelRequests = [];
if (can('inquiry_cancel')) {
    $cancelRequests = $mysqli->query("SELECT i.id, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title,
                                             i.cancel_request_reason, i.cancel_requested_at, u.name AS requested_by
                                        FROM inquiries i
                                        LEFT JOIN users u ON u.id = i.cancel_requested_by
                                       WHERE $scopeWhere AND i.cancel_request_reason IS NOT NULL AND i.cancel_request_reason <> ''
                                         AND i.status NOT IN ('Completed','Cancelled','Not Completed by user')
                                       ORDER BY i.cancel_requested_at ASC")->fetch_all(MYSQLI_ASSOC);
}

// Pipeline status breakdown
$statuses = inquiry_statuses();
$statusCounts = [];
foreach ($statuses as $s) {
    $statusCounts[$s] = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND i.status = '" . $mysqli->real_escape_string($s) . "'")->fetch_assoc()['c'];
}
$grandTotal = array_sum($statusCounts);
$techAccepted = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND i.completion_result = 'Technically Accepted'")->fetch_assoc()['c'];
$techRejected = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scopeWhere AND i.completion_result = 'Technically Rejected'")->fetch_assoc()['c'];

// Inquiries by closing date (upcoming)
$canSeeCustomer = can('customer_identity');
$sql = "SELECT i.id, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.status, i.closing_date, i.assigned_date, i.assignment_closing_date, i.assigned_to,
               u.name AS assigned_name, u.email AS assigned_email, cu.name AS customer_name
        FROM inquiries i
        LEFT JOIN users u ON u.id = i.assigned_to
        LEFT JOIN customers cu ON cu.id = i.customer_id
        WHERE $scopeWhere AND i.status NOT IN ('Completed','Cancelled','Not Completed by user')
        ORDER BY CASE
                   WHEN i.assigned_to IS NULL
                        AND NOT EXISTS (SELECT 1 FROM inquiry_assignments ia0 WHERE ia0.inquiry_id = i.id)
                        THEN 1
                   ELSE CASE i.status
                   WHEN 'Inquiry Received'      THEN 1
                   WHEN 'Price Awaiting'        THEN 2
                   WHEN 'Staff Processing'      THEN 3
                   WHEN 'Pending Clarification' THEN 3
                   WHEN 'Assigned'              THEN 3
                   WHEN 'Priced'                THEN 4
                   WHEN 'Offer Submitted'       THEN 4
                   ELSE 3 END END,
                 CASE WHEN i.status = 'Assigned' THEN 1 ELSE 0 END,
                 (i.closing_date IS NULL), i.closing_date ASC LIMIT 15";
$rows = $mysqli->query($sql);

// Clarifications (scope-aware)
$clarStmt = $mysqli->prepare("SELECT n.id, n.note, n.created_at, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.id AS inq_id, u.name AS staff_name
    FROM inquiry_notes n
    JOIN inquiries i ON i.id = n.inquiry_id
    JOIN users u ON u.id = n.user_id
    WHERE n.note LIKE '[CLARIFICATION REQUESTED]%' AND ($scopeWhere)
      AND i.status NOT IN ('Completed','Cancelled','Not Completed by user')
    ORDER BY n.created_at DESC LIMIT 10");
$clarStmt->execute();
$clarifications = $clarStmt->get_result();

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<div class="dashboard-wrapper">
    <?php if ($migrationNeeded): ?>
    <div class="alert" style="background:var(--warning-light); color:var(--warning); border:1px solid var(--warning); padding:14px 16px; border-radius:8px; margin-bottom:16px;">
        <strong>Database update required.</strong> The inquiries table is missing the new workflow columns.
        Click here to apply it once: <a href="<?= APP_URL ?>/_migrate.php" class="btn btn-sm" style="margin-left:8px;">Run Update</a>
        <div style="margin-top:6px; font-size:0.85rem;">After it finishes, refresh this page. (Delete <code>_migrate.php</code> afterwards.)</div>
    </div>
    <?php endif; ?>

    <div class="dash-hero">
        <div>
            <h1><?= h($greeting) ?>, <?= h($me['name']) ?></h1>
            <p>Inquiry workflow dashboard.</p>
        </div>
        <div class="hero-date">
            <small>Today</small>
            <strong><?= h(date('l, d M Y')) ?></strong>
            <span class="hero-clock" id="hero-clock"><?= h(date('h:i:s A')) ?></span>
        </div>
    </div>

    <?php if ($cancelRequests): ?>
    <div class="card" style="border:1px solid var(--red, #dc2626); margin-bottom:16px;">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
            <h3 class="card-title" style="color:var(--red, #dc2626); margin:0;">Cancellation Requests (<?= count($cancelRequests) ?>)</h3>
            <a class="btn btn-outline btn-sm" href="<?= APP_URL ?>/inquiries/list.php?status=<?= urlencode(CANCEL_REQUEST_FILTER) ?>">View in list</a>
        </div>
        <div class="table-container">
            <table class="table">
                <thead><tr><th>Inquiry</th><th>Requested By</th><th>Date</th><th>Reason</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($cancelRequests as $cr): ?>
                    <tr>
                        <td><strong><?= h($cr['system_ref_no']) ?></strong><small class="text-muted" style="display:block;"><?= h($cr['inquiry_title']) ?></small></td>
                        <td><?= h($cr['requested_by'] ?: '-') ?></td>
                        <td class="text-nowrap"><?= $cr['cancel_requested_at'] ? h(date('d M Y H:i', strtotime($cr['cancel_requested_at']))) : '-' ?></td>
                        <td><?= h(mb_strimwidth((string)$cr['cancel_request_reason'], 0, 120, '…')) ?></td>
                        <td class="text-right"><a class="btn btn-primary btn-sm" href="<?= APP_URL ?>/inquiries/view.php?id=<?= (int)$cr['id'] ?>">Review</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <div class="stat-grid">
        <div class="stat-card stat-blue">
            <div class="stat-icon icon-blue">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            </div>
            <div class="stat-content">
                <span class="stat-label">Open Inquiries</span>
                <span class="stat-num"><?= number_format($totalOpen) ?></span>
                <span class="stat-trend"><?= $totalInquiries ?> total registered</span>
            </div>
        </div>

        <div class="stat-card stat-green">
            <div class="stat-icon icon-green">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            </div>
            <div class="stat-content">
                <span class="stat-label">Completed</span>
                <span class="stat-num"><?= number_format($totalCompleted) ?></span>
                <span class="stat-trend trend-up"><?= h(money_totals($closedValue, ' · ', '0.00')) ?> closed value</span>
            </div>
        </div>

        <div class="stat-card stat-amber">
            <div class="stat-icon icon-amber">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            </div>
            <div class="stat-content">
                <span class="stat-label">Awaiting Pricing</span>
                <span class="stat-num"><?= number_format($pendingPricing) ?></span>
                <span class="stat-trend trend-warn"><?= number_format($staffProcessing) ?> still in staff processing</span>
            </div>
        </div>

        <div class="stat-card stat-red">
            <div class="stat-icon icon-red">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            </div>
            <div class="stat-content">
                <span class="stat-label">Closing Soon / Overdue</span>
                <span class="stat-num text-danger"><?= number_format($dueSoon + $overdue) ?></span>
                <span class="stat-trend trend-danger"><?= $dueSoon ?> within 72h, <?= $overdue ?> overdue</span>
            </div>
        </div>

        <?php if (can('inquiry_view_all')): ?>
        <a class="stat-card stat-red" href="<?= APP_URL ?>/inquiries/list.php?status=<?= urlencode(NOT_COMPLETED_FILTER) ?>" style="text-decoration:none; color:inherit;" title="Inquiries an admin marked as not completed by the user">
            <div class="stat-icon icon-red">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
            </div>
            <div class="stat-content">
                <span class="stat-label">Not Completed by User</span>
                <span class="stat-num text-danger"><?= number_format($notCompleted) ?></span>
                <span class="stat-trend trend-danger">over a week past deadline</span>
            </div>
        </a>
        <?php endif; ?>
    </div>

    <div class="card card-status-breakdown">
        <div class="card-header">
            <h2>Workflow Status</h2>
            <span class="badge-pill"><?= number_format($grandTotal) ?> Total</span>
        </div>
        <div class="card-body">
            <div class="status-card-grid">
                <?php foreach ($statuses as $s): ?>
                    <?php
                        $count = $statusCounts[$s];
                        $percent = $grandTotal > 0 ? round(($count / $grandTotal) * 100, 1) : 0;
                    ?>
                    <a class="status-card" href="<?= APP_URL ?>/inquiries/list.php?status=<?= urlencode($s) ?>" title="View <?= h($s) ?> inquiries">
                        <span class="status-pill <?= status_class($s) ?>"><?= h($s) ?></span>
                        <div class="sc-bottom">
                            <span class="sc-num"><?= number_format($count) ?></span>
                            <span class="sc-pct"><?= $percent ?>%</span>
                        </div>
                    </a>
                <?php endforeach; ?>
                <?php $taPct = $grandTotal > 0 ? round(($techAccepted / $grandTotal) * 100, 1) : 0; ?>
                <a class="status-card" href="<?= APP_URL ?>/inquiries/list.php?completion_result=<?= urlencode('Technically Accepted') ?>" title="View Technically Accepted inquiries">
                    <span class="status-pill status-completed">Technically Accepted</span>
                    <div class="sc-bottom">
                        <span class="sc-num"><?= number_format($techAccepted) ?></span>
                        <span class="sc-pct"><?= $taPct ?>%</span>
                    </div>
                </a>
                <?php $trPct = $grandTotal > 0 ? round(($techRejected / $grandTotal) * 100, 1) : 0; ?>
                <a class="status-card" href="<?= APP_URL ?>/inquiries/list.php?completion_result=<?= urlencode('Technically Rejected') ?>" title="View Technically Rejected inquiries">
                    <span class="status-pill status-cancelled">Technically Rejected</span>
                    <div class="sc-bottom">
                        <span class="sc-num"><?= number_format($techRejected) ?></span>
                        <span class="sc-pct"><?= $trPct ?>%</span>
                    </div>
                </a>
            </div>
        </div>
    </div>

    <?php if ($clarifications->num_rows > 0): ?>
    <div class="card">
        <div class="card-header border-danger">
            <div class="header-with-badge">
                <h2>Pending Clarification Requests</h2>
                <span class="badge badge-danger"><?= $clarifications->num_rows ?> Needs Attention</span>
            </div>
        </div>
        <div class="table-container">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Title / Ref No.</th>
                        <th>From</th>
                        <th>Clarification</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($cl = $clarifications->fetch_assoc()): ?>
                        <tr>
                            <td class="text-muted text-nowrap"><?= h(date('d M Y, H:i', strtotime($cl['created_at']))) ?></td>
                            <td><a class="ref-number" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $cl['inq_id'] ?>"><?= h($cl['system_ref_no']) ?></a></td>
                            <td><?= h($cl['staff_name']) ?></td>
                            <td><span class="truncate-text"><?= h(substr($cl['note'], strlen('[CLARIFICATION REQUESTED] '))) ?></span></td>
                            <td class="text-right"><a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $cl['inq_id'] ?>#notes" class="btn btn-sm btn-primary">Reply</a></td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <h2>Inquiries by Closing Date</h2>
            <span class="text-muted text-sm">Next upcoming 15 items</span>
        </div>
        <div class="table-container">
            <table class="table">
                <thead>
                    <tr>
                        <th>Title / Ref No.</th>
                        <?php if ($canSeeCustomer): ?><th>Customer</th><?php endif; ?>
                        <th>Assignment Closing</th>
                        <th>Status</th>
                        <?php if (is_admin()): ?><th>Closing Date</th><?php endif; ?>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows->num_rows === 0): ?>
                        <tr><td colspan="<?= ($canSeeCustomer ? 5 : 4) + (is_admin() ? 1 : 0) ?>" class="text-center empty-state">No inquiries found.</td></tr>
                    <?php endif; ?>
                    <?php while ($r = $rows->fetch_assoc()):
                        $d = deadline_status($r['closing_date'], $r['status']);
                    ?>
                        <tr>
                            <td>
                                <div class="ref-title-cell">
                                    <span class="inquiry-title"><?= h($r['inquiry_title']) ?></span>
                                    <a class="ref-number" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $r['id'] ?>"><?= h($r['system_ref_no']) ?></a>
                                </div>
                            </td>
                            <?php if ($canSeeCustomer): ?>
                            <td>
                                <div class="user-meta-cell">
                                    <span class="user-name"><?= h($r['customer_name'] ?? '—') ?></span>
                                    <?php if (!is_admin() && $r['assigned_name']): ?>
                                        <span class="user-email"><?= h($r['assigned_name']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <?php endif; ?>
                            <td><?= !empty($r['assignment_closing_date']) ? h(date('d M Y H:i', strtotime($r['assignment_closing_date']))) : '-' ?></td>
                            <td><span class="status-pill <?= status_class($r['status']) ?>"><?= h($r['status']) ?></span></td>
                            <?php if (is_admin()): ?>
                            <td>
                                <div class="deadline-wrapper <?= $d['class'] ?>">
                                    <span><?= $r['closing_date'] ? h(date('d M Y H:i', strtotime($r['closing_date']))) . ' &bull; ' . $d['label'] : $d['label'] ?></span>
                                </div>
                                <?php if ($r['closing_date']): ?>
                                    <div class="dl-countdown" data-due="<?= strtotime($r['closing_date']) ?>"></div>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td class="text-right">
                                <a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $r['id'] ?>" class="btn btn-sm btn-primary"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>View</a>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function () {
    // Server time is used as the reference so a wrong PC clock does not change the countdown.
    var offset = <?= time() ?> * 1000 - Date.now();
    var els = document.querySelectorAll('.dl-countdown[data-due]');
    if (!els.length) return;
    function pad(n) { return n < 10 ? '0' + n : '' + n; }
    function tick() {
        var now = Math.floor((Date.now() + offset) / 1000);
        els.forEach(function (el) {
            var diff = parseInt(el.dataset.due, 10) - now;
            var over = diff < 0;
            diff = Math.abs(diff);
            var d = Math.floor(diff / 86400),
                h = Math.floor(diff % 86400 / 3600),
                m = Math.floor(diff % 3600 / 60),
                s = diff % 60;
            var txt = (d ? d + 'd ' : '') + pad(h) + 'h ' + pad(m) + 'm ' + pad(s) + 's';
            el.textContent = over ? 'Overdue by ' + txt : txt + ' left';
            el.classList.toggle('is-over', over);
        });
    }
    tick();
    setInterval(tick, 1000);
})();
</script>

<script>
(function () {
    // Live clock in the header, using the viewer's own device time.
    var el = document.getElementById('hero-clock');
    if (!el) return;
    function pad(n) { return n < 10 ? '0' + n : '' + n; }
    function tick() {
        var t = new Date();
        var h = t.getHours(), ap = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        el.textContent = pad(h) + ':' + pad(t.getMinutes()) + ':' + pad(t.getSeconds()) + ' ' + ap;
    }
    tick();
    setInterval(tick, 1000);
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
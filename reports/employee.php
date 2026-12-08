<?php
$pageTitle = 'Employee Progress';

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/_employee_lib.php';
require_can('reports_view');

$me = current_user();
$empId = (int)($_GET['id'] ?? 0);
// Staff may only open their own progress page; admins can open anyone's.
if (!can('inquiry_view_all')) $empId = (int)$me['id'];

$uStmt = $mysqli->prepare("SELECT id, name, role, email FROM users WHERE id = ?");
$uStmt->bind_param('i', $empId);
$uStmt->execute();
$emp = $uStmt->get_result()->fetch_assoc();
if (!$emp) {
    flash_set('Employee not found.');
    header('Location: ' . APP_URL . '/reports/index.php?dimension=employee');
    exit;
}

/* Period: empty unless the user selects dates. */
$from = (string)($_GET['from'] ?? '');
$to   = (string)($_GET['to'] ?? '');
if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '';
if ($to !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = '';
if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];

$scopeWhere = inquiry_scope($mysqli);
$pairs = emp_pairs_sql();

function emp_run(mysqli $mysqli, string $sql, string $types, array $params): mysqli_result {
    $st = $mysqli->prepare($sql);
    if ($types !== '') $st->bind_param($types, ...$params);
    $st->execute();
    return $st->get_result();
}

/* ── Summary counts ─────────────────────────────────────────── */
$t = 'i'; $pr = [$empId];
$pw = emp_period_where('p.assigned_at', $from, $to, $t, $pr);
$stats = emp_run($mysqli,
    "SELECT " . emp_count_columns() . "
       FROM $pairs p JOIN inquiries i ON i.id = p.inquiry_id
      WHERE p.user_id = ? AND ($scopeWhere) $pw", $t, $pr)->fetch_assoc();

$t = 'i'; $pr = [$empId];
$qw = emp_period_where('sq.quoted_at', $from, $to, $t, $pr);
$quoteCount = (int)emp_run($mysqli, "SELECT COUNT(*) c FROM supplier_quotations sq WHERE sq.quoted_by = ? $qw", $t, $pr)->fetch_assoc()['c'];

/* ── Inquiries assigned in the period ───────────────────────── */
$t = 'ii'; $pr = [$empId, $empId];
$pw = emp_period_where('p.assigned_at', $from, $to, $t, $pr);
$inqRows = emp_run($mysqli,
    "SELECT i.id, i.inquiry_title, i.status, i.closing_date,
            COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS ref_no,
            p.assigned_at,
            (SELECT COUNT(*) FROM supplier_quotations sq WHERE sq.inquiry_id = i.id AND sq.quoted_by = ?) AS my_quotes,
            (SELECT MAX(l.changed_at) FROM inquiry_status_log l WHERE l.inquiry_id = i.id) AS last_update
       FROM $pairs p JOIN inquiries i ON i.id = p.inquiry_id
      WHERE p.user_id = ? AND ($scopeWhere) $pw
      ORDER BY (i.status IN ('Completed','Cancelled','Not Completed by user')),
               (i.closing_date IS NULL), i.closing_date ASC", $t, $pr)->fetch_all(MYSQLI_ASSOC);

/* ── Recent activity: status changes this employee made ─────── */
$t = 'i'; $pr = [$empId];
$lw = emp_period_where('l.changed_at', $from, $to, $t, $pr);
$activity = emp_run($mysqli,
    "SELECT l.changed_at, l.old_status, l.new_status, i.id AS inquiry_id, i.inquiry_title,
            COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS ref_no
       FROM inquiry_status_log l JOIN inquiries i ON i.id = l.inquiry_id
      WHERE l.changed_by = ? AND ($scopeWhere) $lw
      ORDER BY l.changed_at DESC LIMIT 25", $t, $pr)->fetch_all(MYSQLI_ASSOC);

$selfUrl = APP_URL . '/reports/employee.php';
$backUrl = APP_URL . '/reports/index.php?dimension=employee&from=' . urlencode($from) . '&to=' . urlencode($to);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title"><?= h($emp['name']) ?></h1>
        <p class="page-subtitle"><?= h(role_label($emp['role'])) ?> &middot; progress for
            <?= $from !== '' ? h(date('d M Y', strtotime($from))) : 'all time' ?>
            <?= $from !== '' || $to !== '' ? '&ndash; ' . ($to !== '' ? h(date('d M Y', strtotime($to))) : 'today') : '' ?></p>
    </div>
    <?php if (can('inquiry_view_all')): ?>
        <a class="btn btn-outline" href="<?= h($backUrl) ?>">&larr; All employees</a>
    <?php endif; ?>
</div>

<div class="card">
    <form method="get" class="report-filters">
        <input type="hidden" name="id" value="<?= (int)$empId ?>">
        <div class="rf-row">
            <div class="rf-field">
                <label for="rf-from">From</label>
                <input id="rf-from" type="date" name="from" value="<?= h($from) ?>">
            </div>
            <div class="rf-field">
                <label for="rf-to">To</label>
                <input id="rf-to" type="date" name="to" value="<?= h($to) ?>">
            </div>
            <?php
            $presets = [
                'This month'    => [date('Y-m-01'), date('Y-m-d')],
                'Last month'    => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
                'Last 3 months' => [date('Y-m-d', strtotime('-3 months')), date('Y-m-d')],
                'This year'     => [date('Y-01-01'), date('Y-m-d')],
                'All time'      => ['', ''],
            ];
            $activePreset = '';
            foreach ($presets as $pLabel => [$pFrom, $pTo]) {
                if ($from === $pFrom && $to === $pTo) { $activePreset = $pLabel; break; }
            }
            ?>
            <div class="rf-field rf-range">
                <label for="rf-range">Quick range</label>
                <select id="rf-range"
                        onchange="var o=this.options[this.selectedIndex]; if(!o.dataset.custom){var f=this.form; f.from.value=o.dataset.from; f.to.value=o.dataset.to; f.submit();}">
                    <?php if ($activePreset === ''): ?><option data-custom="1" selected>Custom</option><?php endif; ?>
                    <?php foreach ($presets as $pLabel => [$pFrom, $pTo]): ?>
                        <option data-from="<?= h($pFrom) ?>" data-to="<?= h($pTo) ?>" <?= $activePreset === $pLabel ? 'selected' : '' ?>><?= h($pLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="rf-actions">
                <button class="btn" type="submit">Apply</button>
            </div>
        </div>
    </form>
</div>

<?php
$chartBase = max(0, (int)($stats['assigned'] ?? 0));
$chartRows = [
    ['label' => 'In Progress',      'count' => (int)($stats['in_progress'] ?? 0),   'color' => '#6366f1'],
    ['label' => 'Priced',           'count' => (int)($stats['priced'] ?? 0),        'color' => '#3b82f6'],
    ['label' => 'Completed',        'count' => (int)($stats['completed'] ?? 0),     'color' => '#16a34a'],
    ['label' => 'Cancelled',        'count' => (int)($stats['cancelled'] ?? 0),     'color' => '#94a3b8'],
    ['label' => 'Not Completed',    'count' => (int)($stats['not_completed'] ?? 0), 'color' => '#f59e0b'],
];
$openCount = (int)($stats['in_progress'] ?? 0) + (int)($stats['priced'] ?? 0);
$closedCount = (int)($stats['completed'] ?? 0) + (int)($stats['cancelled'] ?? 0) + (int)($stats['not_completed'] ?? 0);
$overdueCount = (int)($stats['overdue'] ?? 0);
$donutStops = [];
$acc = 0.0;
foreach ($chartRows as $cr) {
    $pct = $chartBase > 0 ? ($cr['count'] / $chartBase * 100) : 0;
    $start = $acc;
    $acc += $pct;
    $donutStops[] = $cr['color'] . ' ' . number_format($start, 4, '.', '') . '% ' . number_format($acc, 4, '.', '') . '%';
}
$donutBg = $chartBase > 0 && $acc > 0 ? 'conic-gradient(' . implode(', ', $donutStops) . ')' : 'conic-gradient(#e5e7eb 0 100%)';
$allStatuses = [
    ['label' => 'Total Assigned',      'count' => $chartBase,    'color' => '#0f172a'],
    ['label' => 'Open',                'count' => $openCount,    'color' => '#2563eb'],
    ['label' => 'In Progress',         'count' => (int)($stats['in_progress'] ?? 0),   'color' => '#6366f1'],
    ['label' => 'Priced',              'count' => (int)($stats['priced'] ?? 0),        'color' => '#3b82f6'],
    ['label' => 'Completed',           'count' => (int)($stats['completed'] ?? 0),     'color' => '#16a34a'],
    ['label' => 'Technically Accepted','count' => (int)($stats['tech_accepted'] ?? 0), 'color' => '#059669'],
    ['label' => 'Technically Rejected','count' => (int)($stats['tech_rejected'] ?? 0), 'color' => '#dc2626'],
    ['label' => 'Closed',              'count' => $closedCount,  'color' => '#64748b'],
    ['label' => 'Cancelled',           'count' => (int)($stats['cancelled'] ?? 0),     'color' => '#94a3b8'],
    ['label' => 'Not Completed',       'count' => (int)($stats['not_completed'] ?? 0), 'color' => '#f59e0b'],
    ['label' => 'Overdue',             'count' => $overdueCount, 'color' => '#b91c1c'],
];
?>
<div class="card">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <h3 class="card-title">Inquiry Status Overview</h3>
        <span class="text-muted text-sm">All statuses (<?= $chartBase ?> assigned)</span>
    </div>
    <div style="display:flex;gap:24px;align-items:center;flex-wrap:wrap;padding:10px 0 4px;">
        <div style="position:relative;width:170px;height:170px;flex:0 0 170px;">
            <div style="width:170px;height:170px;border-radius:50%;background:<?= h($donutBg) ?>;"></div>
            <div style="position:absolute;inset:28px;border-radius:50%;background:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;line-height:1.2;">
                <div style="font-size:1.5rem;font-weight:700;color:#0f172a;"><?= $chartBase ?></div>
                <div style="font-size:.72rem;color:#64748b;">Total</div>
            </div>
        </div>
        <div style="flex:1;min-width:260px;">
            <div style="display:flex;height:18px;border-radius:9px;overflow:hidden;background:#e5e7eb;margin-bottom:12px;">
                <?php foreach ($chartRows as $cr):
                    $pct = $chartBase > 0 ? ($cr['count'] / $chartBase * 100) : 0;
                    if ($pct <= 0) continue; ?>
                    <div style="width:<?= h(number_format($pct, 4, '.', '')) ?>%;background:<?= h($cr['color']) ?>;" title="<?= h($cr['label']) ?>: <?= h((string)$cr['count']) ?> (<?= h(number_format($pct, 1)) ?>%)"></div>
                <?php endforeach; ?>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px 14px;font-size:.85rem;">
                <?php foreach ($allStatuses as $s):
                    $pct = $chartBase > 0 ? round($s['count'] / $chartBase * 100, 1) : 0;
                    $pctLabel = in_array($s['label'], ['Overdue'], true) ? '' : ' (' . number_format($pct, 1) . '%)'; ?>
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;border-bottom:1px dashed #edf2f7;padding-bottom:4px;">
                        <span style="display:inline-flex;align-items:center;gap:6px;min-width:0;">
                            <span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:<?= h($s['color']) ?>;flex:0 0 10px;"></span>
                            <span><?= h($s['label']) ?></span>
                        </span>
                        <span><strong><?= (int)$s['count'] ?></strong><span class="text-muted"><?= h($pctLabel) ?></span></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<div class="emp-stats">
    <div class="emp-stat"><span>Assigned</span><strong><?= (int)$stats['assigned'] ?></strong></div>
    <div class="emp-stat is-indigo"><span>In progress</span><strong><?= (int)$stats['in_progress'] ?></strong></div>
    <div class="emp-stat is-blue"><span>Priced</span><strong><?= (int)$stats['priced'] ?></strong></div>
    <div class="emp-stat is-green"><span>Completed</span><strong><?= (int)$stats['completed'] ?></strong></div>
    <div class="emp-stat is-green"><span>Tech. Accepted</span><strong><?= (int)($stats['tech_accepted'] ?? 0) ?></strong></div>
    <div class="emp-stat is-red"><span>Tech. Rejected</span><strong><?= (int)($stats['tech_rejected'] ?? 0) ?></strong></div>
    <div class="emp-stat is-grey"><span>Cancelled</span><strong><?= (int)$stats['cancelled'] ?></strong></div>
    <div class="emp-stat is-orange"><span>Not Completed by User</span><strong><?= (int)$stats['not_completed'] ?></strong></div>
    <div class="emp-stat is-red"><span>Overdue</span><strong><?= (int)$stats['overdue'] ?></strong></div>
    <div class="emp-stat"><span>Supplier quotes added</span><strong><?= $quoteCount ?></strong></div>
</div>

<div class="card">
    <div class="card-header"><h3 class="card-title">Inquiries (<?= count($inqRows) ?>)</h3></div>
    <?php if (!$inqRows): ?>
        <p class="text-muted" style="padding:12px 0;">No inquiries were assigned to <?= h($emp['name']) ?> in this period.</p>
    <?php else: ?>
    <div style="overflow-x:auto;">
    <table>
        <thead>
            <tr>
                <th>Title / Ref No.</th>
                <th>Status</th>
                <th>Assigned On</th>
                <th>Closing Date</th>
                <th>Quotes Added</th>
                <th>Last Update</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($inqRows as $r): $d = deadline_status($r['closing_date'], $r['status']); ?>
            <tr>
                <td><?= h($r['inquiry_title']) ?><br><small class="text-muted"><?= h($r['ref_no']) ?></small></td>
                <td><span class="status-pill <?= status_class($r['status']) ?>"><?= h($r['status']) ?></span></td>
                <td class="text-nowrap"><?= $r['assigned_at'] ? h(date('d M Y', strtotime($r['assigned_at']))) : '-' ?></td>
                <td class="text-nowrap"><span class="<?= $d['class'] ?>"><?= $r['closing_date'] ? h(date('d M Y', strtotime($r['closing_date']))) : h($d['label']) ?></span></td>
                <td><?= (int)$r['my_quotes'] ?></td>
                <td class="text-nowrap"><?= $r['last_update'] ? h(date('d M Y H:i', strtotime($r['last_update']))) : '-' ?></td>
                <td class="text-right"><a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/inquiries/view.php?id=<?= (int)$r['id'] ?>">View</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>



<?php require_once __DIR__ . '/../includes/footer.php'; ?>

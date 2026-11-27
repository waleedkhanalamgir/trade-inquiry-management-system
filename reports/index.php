<?php
$pageTitle = 'Reports';

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_can('reports_view');

$canSeeCustomer = can('customer_identity');
$dimensionOptions = [
    'customer' => 'Customer-wise',
    'supplier' => 'Supplier-wise',
    'product'  => 'Product-wise',
    'employee' => 'Employee-wise',
    'monthly'  => 'Monthly / Yearly',
];
if (!$canSeeCustomer) unset($dimensionOptions['customer']);
$defaultDimension = $canSeeCustomer ? 'customer' : 'supplier';

$dimension = $_GET['dimension'] ?? $defaultDimension;
if (!in_array($dimension, array_keys($dimensionOptions), true)) {
    $dimension = $defaultDimension;
}
$from = $_GET['from'] ?? '';
$to = $_GET['to'] ?? '';
// Accept only real dates (YYYY-MM-DD).
if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '';
if ($to !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = '';
// Performance is judged per period: the employee report opens on this month.
if ($dimension === 'employee' && !isset($_GET['from']) && !isset($_GET['to'])) {
    $from = date('Y-m-01');
    $to = date('Y-m-d');
}
if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];
// Free-text search, applied to the main name column of each report.
$q = trim((string)($_GET['q'] ?? ''));
$qLike = '%' . addcslashes($q, '%_\\') . '%';
$scopeWhere = inquiry_scope($mysqli);

$dateWhere = "($scopeWhere)";
$dateParams = [];
$dateTypes = '';
if ($from !== '') {
    $dateWhere .= " AND i.created_at >= ?";
    $dateParams[] = $from . ' 00:00:00';
    $dateTypes .= 's';
}
if ($to !== '') {
    $dateWhere .= " AND i.created_at <= ?";
    $dateParams[] = $to . ' 23:59:59';
    $dateTypes .= 's';
}

function reports_run(mysqli $mysqli, string $sql, string $types = '', array $params = []): mysqli_result {
    $stmt = $mysqli->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    return $stmt->get_result();
}

/* ------------------------------------------------------------------
 * Build each dimension's dataset + CSV renderer
 * ----------------------------------------------------------------- */
$rows = null;
$renderCsv = null;
$columns = [];

/* ------------------------------------------------------------------
 * Customer-wise
 * ----------------------------------------------------------------- */
if ($dimension === 'customer') {
    $sql = "SELECT c.id, c.name,
                   COUNT(i.id) AS total_inquiries,
                   SUM(i.status = 'Completed') AS completed,
                   SUM(i.status = 'Cancelled') AS cancelled,
                   SUM(IF(i.status = 'Completed', COALESCE(i.authorized_price, i.sales_value), 0)) AS closed_value
            FROM customers c
            LEFT JOIN inquiries i ON i.customer_id = c.id
            WHERE $dateWhere" . ($q !== '' ? " AND c.name LIKE ?" : '') . "
            GROUP BY c.id, c.name
            ORDER BY total_inquiries DESC, c.name ASC";
    $rows = $q !== ''
        ? reports_run($mysqli, $sql, $dateTypes . 's', array_merge($dateParams, [$qLike]))
        : reports_run($mysqli, $sql, $dateTypes, $dateParams);

    // Closed value per currency (different currencies are never added together).
    $valueMap = money_totals_map(reports_run($mysqli,
        "SELECT i.customer_id AS k, i.currency AS cur, SUM(COALESCE(i.authorized_price, i.sales_value)) AS amt
           FROM inquiries i
          WHERE $dateWhere AND i.status = 'Completed'
          GROUP BY i.customer_id, i.currency", $dateTypes, $dateParams));

    $renderCsv = function (mysqli_result $rows) use ($valueMap) {
        fputcsv(fopen('php://output', 'w'), ['Customer', 'Inquiries', 'Completed', 'Cancelled', 'Completion Rate %', 'Closed Value']);
        while ($r = $rows->fetch_assoc()) {
            $rate = ($r['completed'] + $r['cancelled']) > 0 ? round($r['completed'] / ($r['completed'] + $r['cancelled']) * 100, 1) : 0;
            fputcsv(fopen('php://output', 'w'), [$r['name'], $r['total_inquiries'], $r['completed'], $r['cancelled'], $rate, money_totals($valueMap[$r['id']] ?? [], '; ', '0.00')]);
        }
    };
    $columns = ['Customer', 'Inquiries', 'Completed', 'Cancelled', 'Completion Rate', 'Closed Value'];
}

/* ------------------------------------------------------------------
 * Supplier-wise
 * ----------------------------------------------------------------- */
if ($dimension === 'supplier') {
    $sql = "SELECT s.id, s.name,
                   COUNT(DISTINCT r.id) AS rfqs,
                   COUNT(DISTINCT sq.id) AS quotes,
                   COALESCE(SUM(sq.quoted_price * sq.quantity), 0) AS quote_value
            FROM suppliers s
            LEFT JOIN rfqs r ON r.supplier_id = s.id
            LEFT JOIN supplier_quotations sq ON sq.supplier_id = s.id
            LEFT JOIN inquiries i ON i.id = COALESCE(r.inquiry_id, sq.inquiry_id)
            WHERE $dateWhere" . ($q !== '' ? " AND s.name LIKE ?" : '') . "
            GROUP BY s.id, s.name
            ORDER BY quotes DESC, rfqs DESC, s.name ASC";
    $rows = $q !== ''
        ? reports_run($mysqli, $sql, $dateTypes . 's', array_merge($dateParams, [$qLike]))
        : reports_run($mysqli, $sql, $dateTypes, $dateParams);

    // Quoted value per currency, counted once per quotation.
    $valueMap = money_totals_map(reports_run($mysqli,
        "SELECT sq.supplier_id AS k, sq.currency AS cur, SUM(sq.quoted_price * sq.quantity) AS amt
           FROM supplier_quotations sq
           LEFT JOIN inquiries i ON i.id = sq.inquiry_id
          WHERE sq.supplier_id IS NOT NULL AND $dateWhere
          GROUP BY sq.supplier_id, sq.currency", $dateTypes, $dateParams));

    $renderCsv = function (mysqli_result $rows) use ($valueMap) {
        fputcsv(fopen('php://output', 'w'), ['Supplier', 'RFQs', 'Quotations', 'Quoted Value']);
        while ($r = $rows->fetch_assoc()) {
            fputcsv(fopen('php://output', 'w'), [$r['name'], $r['rfqs'], $r['quotes'], money_totals($valueMap[$r['id']] ?? [], '; ', '0.00')]);
        }
    };
    $columns = ['Supplier', 'RFQs', 'Quotations', 'Quoted Value'];
}

/* ------------------------------------------------------------------
 * Product-wise
 * ----------------------------------------------------------------- */
if ($dimension === 'product') {
    $sql = "SELECT ii.item_name, MAX(it.category) AS category,
                   COUNT(DISTINCT ii.inquiry_id) AS inquiries,
                   SUM(ii.quantity) AS total_qty
            FROM inquiry_items ii
            LEFT JOIN items it ON it.id = ii.item_id
            LEFT JOIN inquiries i ON i.id = ii.inquiry_id
            WHERE $dateWhere" . ($q !== '' ? " AND (ii.item_name LIKE ? OR it.category LIKE ?)" : '') . "
            GROUP BY ii.item_name
            ORDER BY inquiries DESC, total_qty DESC";
    $rows = $q !== ''
        ? reports_run($mysqli, $sql, $dateTypes . 'ss', array_merge($dateParams, [$qLike, $qLike]))
        : reports_run($mysqli, $sql, $dateTypes, $dateParams);

    $renderCsv = function (mysqli_result $rows) {
        fputcsv(fopen('php://output', 'w'), ['Item', 'Category', 'Inquiries', 'Total Qty']);
        while ($r = $rows->fetch_assoc()) {
            fputcsv(fopen('php://output', 'w'), [$r['item_name'], $r['category'], $r['inquiries'], $r['total_qty']]);
        }
    };
    $columns = ['Item', 'Category', 'Inquiries', 'Total Qty'];
}

/* ------------------------------------------------------------------
 * Employee-wise
 * ----------------------------------------------------------------- */
if ($dimension === 'employee') {
    require_once __DIR__ . '/_employee_lib.php';
    $eTypes = '';
    $eParams = [];
    $pairPeriod = emp_period_where('p.assigned_at', $from, $to, $eTypes, $eParams);
    $quotePeriod = emp_period_where('sq.quoted_at', $from, $to, $eTypes, $eParams);
    // Admins are listed only when they actually have inquiries assigned.
    $sql = "SELECT u.id, u.name, u.role, c.*,
                   (SELECT COUNT(*) FROM supplier_quotations sq
                     WHERE sq.quoted_by = u.id $quotePeriod) AS quotes
            FROM users u
            LEFT JOIN (
                SELECT p.user_id, " . emp_count_columns() . "
                  FROM " . emp_pairs_sql() . " p
                  JOIN inquiries i ON i.id = p.inquiry_id
                 WHERE ($scopeWhere) $pairPeriod
                 GROUP BY p.user_id
            ) c ON c.user_id = u.id
            WHERE u.is_active = 1 AND (u.role <> 'admin' OR c.assigned > 0)" . ($q !== '' ? " AND u.name LIKE ?" : '') . "
            ORDER BY u.name ASC";
    if ($q !== '') { $eTypes .= 's'; $eParams[] = $qLike; }
    // Both period filters take the same from/to values, so their order in $eParams doesn't matter.
    $rows = reports_run($mysqli, $sql, $eTypes, $eParams);

    $renderCsv = function (mysqli_result $rows) {
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Employee', 'Role', 'Assigned', 'In Progress', 'Priced', 'Completed', 'Cancelled', 'Not Completed by User', 'Overdue', 'Supplier Quotes Added']);
        while ($r = $rows->fetch_assoc()) {
            fputcsv($out, [$r['name'], role_label($r['role']), (int)$r['assigned'], (int)$r['in_progress'], (int)$r['priced'],
                (int)$r['completed'], (int)$r['cancelled'], (int)$r['not_completed'], (int)$r['overdue'], (int)$r['quotes']]);
        }
    };
    $columns = ['Employee', 'Role', 'Assigned', 'In Progress', 'Priced', 'Completed', 'Cancelled', 'Not Completed', 'Overdue', 'Quotes Added', ''];
}

/* ------------------------------------------------------------------
 * Monthly
 * ----------------------------------------------------------------- */
if ($dimension === 'monthly') {
    $sql = "SELECT DATE_FORMAT(i.created_at, '%Y-%m') AS ym,
                   COUNT(i.id) AS new_inquiries,
                   SUM(i.status = 'Completed') AS completed,
                   SUM(i.status = 'Cancelled') AS cancelled,
                   SUM(IF(i.status = 'Completed', COALESCE(i.authorized_price, i.sales_value), 0)) AS closed_value
            FROM inquiries i
            WHERE $dateWhere
            GROUP BY ym" . ($q !== '' ? " HAVING ym LIKE ?" : '') . "
            ORDER BY ym ASC";
    $rows = $q !== ''
        ? reports_run($mysqli, $sql, $dateTypes . 's', array_merge($dateParams, [$qLike]))
        : reports_run($mysqli, $sql, $dateTypes, $dateParams);

    $valueMap = money_totals_map(reports_run($mysqli,
        "SELECT DATE_FORMAT(i.created_at, '%Y-%m') AS k, i.currency AS cur, SUM(COALESCE(i.authorized_price, i.sales_value)) AS amt
           FROM inquiries i
          WHERE $dateWhere AND i.status = 'Completed'
          GROUP BY k, i.currency", $dateTypes, $dateParams));

    $renderCsv = function (mysqli_result $rows) use ($valueMap) {
        fputcsv(fopen('php://output', 'w'), ['Month', 'New Inquiries', 'Completed', 'Cancelled', 'Closed Value']);
        while ($r = $rows->fetch_assoc()) {
            fputcsv(fopen('php://output', 'w'), [$r['ym'], $r['new_inquiries'], $r['completed'], $r['cancelled'], money_totals($valueMap[$r['ym']] ?? [], '; ', '0.00')]);
        }
    };
    $columns = ['Month', 'New Inquiries', 'Completed', 'Cancelled', 'Closed Value'];
}

// CSV export happens before any further HTML output
if (isset($_GET['export']) && $_GET['export'] === '1') {
    if (!$renderCsv) exit;
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report-' . $dimension . '-' . date('Ymd') . '.csv"');
    $renderCsv($rows);
    exit;
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Reports</h1>
        <p class="page-subtitle">Business reports <?= $canSeeCustomer ? 'by customer, supplier, product, employee and month' : 'by supplier, product, employee and month' ?>.</p>
    </div>
</div>

<div class="card">
    <form method="get" data-live-search class="report-filters">
        <div class="rf-row">
            <?php $qPlaceholder = [
                'customer' => 'Customer name…', 'supplier' => 'Supplier name…', 'product' => 'Item or category…',
                'employee' => 'Employee name…', 'monthly' => 'e.g. 2026-11',
            ][$dimension] ?? 'Search…'; ?>
            <div class="rf-field rf-search">
                <label for="rf-q">Search</label>
                <input id="rf-q" type="text" name="q" value="<?= h($q) ?>" placeholder="<?= h($qPlaceholder) ?>" autocomplete="off">
            </div>
            <div class="rf-field rf-report">
                <label for="rf-dimension">Report</label>
                <select id="rf-dimension" name="dimension" onchange="this.form.requestSubmit()">
                    <?php foreach ($dimensionOptions as $val => $label): ?>
                        <option value="<?= $val ?>" <?= $dimension === $val ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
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
                        onchange="var o=this.options[this.selectedIndex]; if(!o.dataset.custom){var f=this.form; f.from.value=o.dataset.from; f.to.value=o.dataset.to; f.requestSubmit();}">
                    <?php if ($activePreset === ''): ?>
                        <option data-custom="1" selected>Custom</option>
                    <?php endif; ?>
                    <?php foreach ($presets as $pLabel => [$pFrom, $pTo]): ?>
                        <option data-from="<?= h($pFrom) ?>" data-to="<?= h($pTo) ?>" <?= $activePreset === $pLabel ? 'selected' : '' ?>><?= h($pLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="rf-actions">
                <button class="btn" type="submit">Apply</button>
                <button class="btn btn-outline" type="submit" name="export" value="1">Export CSV</button>
            </div>
        </div>
    </form>
</div>

<div class="card" data-search-results>
<table>
        <thead>
            <tr>
                <?php foreach ($columns as $col): ?><th><?= h($col) ?></th><?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
        <?php if ($rows->num_rows === 0): ?>
            <tr><td colspan="<?= count($columns) ?>" class="text-center empty-state">No data found for the selected range.</td></tr>
        <?php endif; ?>

        <?php if ($dimension === 'customer'): ?>
            <?php while ($r = $rows->fetch_assoc()):
                $rate = ($r['completed'] + $r['cancelled']) > 0 ? round($r['completed'] / ($r['completed'] + $r['cancelled']) * 100, 1) : 0;
            ?>
                <tr>
                    <td><a href="<?= APP_URL ?>/customers/view.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a></td>
                    <td><?= (int)$r['total_inquiries'] ?></td>
                    <td><span class="status-pill status-completed"><?= (int)$r['completed'] ?></span></td>
                    <td><span class="status-pill status-cancelled"><?= (int)$r['cancelled'] ?></span></td>
                    <td><?= $rate ?>%</td>
                    <td><strong><?= h(money_totals($valueMap[$r['id']] ?? [], ' · ', '0.00')) ?></strong></td>
                </tr>
            <?php endwhile; ?>

        <?php elseif ($dimension === 'supplier'): ?>
            <?php while ($r = $rows->fetch_assoc()): ?>
                <tr>
                    <td><a href="<?= APP_URL ?>/suppliers/view.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a></td>
                    <td><?= (int)$r['rfqs'] ?></td>
                    <td><?= (int)$r['quotes'] ?></td>
                    <td><strong><?= h(money_totals($valueMap[$r['id']] ?? [], ' · ', '0.00')) ?></strong></td>
                </tr>
            <?php endwhile; ?>

        <?php elseif ($dimension === 'product'): ?>
            <?php while ($r = $rows->fetch_assoc()): ?>
                <tr>
                    <td><?= h($r['item_name']) ?></td>
                    <td><?= h($r['category'] ?: '-') ?></td>
                    <td><?= (int)$r['inquiries'] ?></td>
                    <td><?= h(money((float)$r['total_qty'])) ?></td>
                </tr>
            <?php endwhile; ?>

        <?php elseif ($dimension === 'employee'): ?>
            <?php while ($r = $rows->fetch_assoc()):
                $r += ['assigned' => 0, 'in_progress' => 0, 'priced' => 0, 'completed' => 0, 'lost' => 0, 'cancelled' => 0, 'not_completed' => 0, 'overdue' => 0];
                $empUrl = APP_URL . '/reports/employee.php?id=' . (int)$r['id'] . '&from=' . urlencode($from) . '&to=' . urlencode($to);
            ?>
                <tr>
                    <td><a href="<?= h($empUrl) ?>"><strong><?= h($r['name']) ?></strong></a></td>
                    <td><?= h(role_label($r['role'])) ?></td>
                    <td><?= (int)$r['assigned'] ?></td>
                    <td><span class="status-pill status-staff-processing"><?= (int)$r['in_progress'] ?></span></td>
                    <td><span class="status-pill status-priced"><?= (int)$r['priced'] ?></span></td>
                    <td><span class="status-pill status-completed"><?= (int)$r['completed'] ?></span></td>
                    <td><span class="status-pill status-cancelled"><?= (int)$r['cancelled'] ?></span></td>
                    <td><span class="status-pill status-not-completed"><?= (int)$r['not_completed'] ?></span></td>
                    <td><?= (int)$r['overdue'] > 0 ? '<strong style="color:var(--red);">' . (int)$r['overdue'] . '</strong>' : '0' ?></td>
                    <td><?= (int)$r['quotes'] ?></td>
                    <td class="text-right"><a class="btn btn-sm btn-outline" href="<?= h($empUrl) ?>">View</a></td>
                </tr>
            <?php endwhile; ?>

        <?php elseif ($dimension === 'monthly'): ?>
            <?php while ($r = $rows->fetch_assoc()): ?>
                <tr>
                    <td><strong><?= h($r['ym']) ?></strong></td>
                    <td><?= (int)$r['new_inquiries'] ?></td>
                    <td><span class="status-pill status-completed"><?= (int)$r['completed'] ?></span></td>
                    <td><span class="status-pill status-cancelled"><?= (int)$r['cancelled'] ?></span></td>
                    <td><strong><?= h(money_totals($valueMap[$r['ym']] ?? [], ' · ', '0.00')) ?></strong></td>
                </tr>
            <?php endwhile; ?>
        <?php endif; ?>
        </tbody>
    </table>
    <p style="text-align:center; font-size:0.82rem; color:var(--text-muted); margin-top:10px;">
        Report period: <?= $from !== '' ? h($from) : 'all time' ?> to <?= $to !== '' ? h($to) : 'today' ?>
    </p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
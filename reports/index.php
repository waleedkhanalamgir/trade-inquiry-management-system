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
            WHERE $dateWhere
            GROUP BY c.id, c.name
            ORDER BY closed_value DESC, total_inquiries DESC";
    $rows = reports_run($mysqli, $sql, $dateTypes, $dateParams);

    $renderCsv = function (mysqli_result $rows) {
        fputcsv(fopen('php://output', 'w'), ['Customer', 'Inquiries', 'Completed', 'Cancelled', 'Completion Rate %', 'Closed Value']);
        while ($r = $rows->fetch_assoc()) {
            $rate = ($r['completed'] + $r['cancelled']) > 0 ? round($r['completed'] / ($r['completed'] + $r['cancelled']) * 100, 1) : 0;
            fputcsv(fopen('php://output', 'w'), [$r['name'], $r['total_inquiries'], $r['completed'], $r['cancelled'], $rate, number_format((float)$r['closed_value'], 2)]);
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
            WHERE $dateWhere
            GROUP BY s.id, s.name
            ORDER BY quote_value DESC, rfqs DESC";
    $rows = reports_run($mysqli, $sql, $dateTypes, $dateParams);

    $renderCsv = function (mysqli_result $rows) {
        fputcsv(fopen('php://output', 'w'), ['Supplier', 'RFQs', 'Quotations', 'Quoted Value']);
        while ($r = $rows->fetch_assoc()) {
            fputcsv(fopen('php://output', 'w'), [$r['name'], $r['rfqs'], $r['quotes'], number_format((float)$r['quote_value'], 2)]);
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
            WHERE $dateWhere
            GROUP BY ii.item_name
            ORDER BY inquiries DESC, total_qty DESC";
    $rows = reports_run($mysqli, $sql, $dateTypes, $dateParams);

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
    $sql = "SELECT u.id, u.name, u.role,
                   COUNT(i.id) AS handled,
                   SUM(i.status = 'Completed') AS completed,
                   SUM(i.status = 'Cancelled') AS cancelled,
                   SUM(IF(i.status = 'Completed', COALESCE(i.authorized_price, i.sales_value), 0)) AS closed_value
            FROM users u
            LEFT JOIN inquiries i
                   ON (i.assigned_to = u.id
                       OR EXISTS (SELECT 1 FROM inquiry_assignments ia WHERE ia.inquiry_id = i.id AND ia.user_id = u.id))
                  AND $dateWhere
            WHERE u.is_active = 1
            GROUP BY u.id, u.name, u.role
            ORDER BY closed_value DESC, handled DESC";
    $rows = reports_run($mysqli, $sql, $dateTypes, $dateParams);

    $renderCsv = function (mysqli_result $rows) {
        fputcsv(fopen('php://output', 'w'), ['Employee', 'Role', 'Inquiries', 'Completed', 'Cancelled', 'Completion Rate %', 'Closed Value']);
        while ($r = $rows->fetch_assoc()) {
            $rate = ($r['completed'] + $r['cancelled']) > 0 ? round($r['completed'] / ($r['completed'] + $r['cancelled']) * 100, 1) : 0;
            fputcsv(fopen('php://output', 'w'), [$r['name'], role_label($r['role']), $r['handled'], $r['completed'], $r['cancelled'], $rate, number_format((float)$r['closed_value'], 2)]);
        }
    };
    $columns = ['Employee', 'Role', 'Inquiries', 'Completed', 'Cancelled', 'Completion Rate', 'Closed Value'];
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
            GROUP BY ym
            ORDER BY ym ASC";
    $rows = reports_run($mysqli, $sql, $dateTypes, $dateParams);

    $renderCsv = function (mysqli_result $rows) {
        fputcsv(fopen('php://output', 'w'), ['Month', 'New Inquiries', 'Completed', 'Cancelled', 'Closed Value']);
        while ($r = $rows->fetch_assoc()) {
            fputcsv(fopen('php://output', 'w'), [$r['ym'], $r['new_inquiries'], $r['completed'], $r['cancelled'], number_format((float)$r['closed_value'], 2)]);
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
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div>
            <label>Report</label>
            <select name="dimension" onchange="this.form.requestSubmit()">
                <?php foreach ($dimensionOptions as $val => $label): ?>
                    <option value="<?= $val ?>" <?= $dimension === $val ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label>From</label>
            <input type="date" name="from" value="<?= h($from) ?>">
        </div>
        <div>
            <label>To</label>
            <input type="date" name="to" value="<?= h($to) ?>">
        </div>
        <div style="display:flex; gap:4px; flex-wrap:wrap;">
            <?php
            $presets = [
                'This month' => [date('Y-m-01'), date('Y-m-d')],
                'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
                'Last 3 months' => [date('Y-m-d', strtotime('-3 months')), date('Y-m-d')],
                'This year' => [date('Y-01-01'), date('Y-m-d')],
                'All time' => ['', ''],
            ];
            foreach ($presets as $pLabel => [$pFrom, $pTo]):
                $active = ($from === $pFrom && $to === $pTo);
            ?>
                <button type="button" class="btn btn-sm <?= $active ? '' : 'btn-outline' ?>"
                        onclick="var f=this.form; f.from.value='<?= $pFrom ?>'; f.to.value='<?= $pTo ?>'; f.requestSubmit();"><?= h($pLabel) ?></button>
            <?php endforeach; ?>
        </div>
        <div>
            <button class="btn btn-sm" type="submit">Apply</button>
        </div>
        <div>
            <button class="btn btn-outline btn-sm" type="submit" name="export" value="1">Export CSV</button>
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
                    <td><strong><?= h(money((float)$r['closed_value'])) ?></strong></td>
                </tr>
            <?php endwhile; ?>

        <?php elseif ($dimension === 'supplier'): ?>
            <?php while ($r = $rows->fetch_assoc()): ?>
                <tr>
                    <td><a href="<?= APP_URL ?>/suppliers/view.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a></td>
                    <td><?= (int)$r['rfqs'] ?></td>
                    <td><?= (int)$r['quotes'] ?></td>
                    <td><strong><?= h(money((float)$r['quote_value'])) ?></strong></td>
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
                $rate = ($r['completed'] + $r['cancelled']) > 0 ? round($r['completed'] / ($r['completed'] + $r['cancelled']) * 100, 1) : 0;
            ?>
                <tr>
                    <td><?= h($r['name'] ?: 'Unassigned') ?></td>
                    <td><?= h(role_label($r['role'])) ?></td>
                    <td><?= (int)$r['handled'] ?></td>
                    <td><span class="status-pill status-completed"><?= (int)$r['completed'] ?></span></td>
                    <td><span class="status-pill status-cancelled"><?= (int)$r['cancelled'] ?></span></td>
                    <td><?= $rate ?>%</td>
                    <td><strong><?= h(money((float)$r['closed_value'])) ?></strong></td>
                </tr>
            <?php endwhile; ?>

        <?php elseif ($dimension === 'monthly'): ?>
            <?php while ($r = $rows->fetch_assoc()): ?>
                <tr>
                    <td><strong><?= h($r['ym']) ?></strong></td>
                    <td><?= (int)$r['new_inquiries'] ?></td>
                    <td><span class="status-pill status-completed"><?= (int)$r['completed'] ?></span></td>
                    <td><span class="status-pill status-cancelled"><?= (int)$r['cancelled'] ?></span></td>
                    <td><strong><?= h(money((float)$r['closed_value'])) ?></strong></td>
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
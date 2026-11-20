<?php
$pageTitle = 'Quotations';
require_once __DIR__ . '/../includes/header.php';
require_can('quotes_view');

$scopeWhere = inquiry_scope($mysqli);
$statusFilter = $_GET['status'] ?? '';
$searchQuery = trim($_GET['q'] ?? '');
$canSeeCustomer = can('customer_identity');
$params = [];
$types = '';

$countSql = "SELECT COUNT(*) AS c FROM customer_quotations q
             LEFT JOIN inquiries i ON i.id = q.inquiry_id
             LEFT JOIN customers c ON c.id = q.customer_id WHERE ($scopeWhere)";
$dataSql = "SELECT q.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, c.name AS customer_name
            FROM customer_quotations q
            LEFT JOIN inquiries i ON i.id = q.inquiry_id
            LEFT JOIN customers c ON c.id = q.customer_id
            WHERE ($scopeWhere)";

if ($statusFilter !== '') {
    $countSql .= " AND q.status = ?";
    $dataSql .= " AND q.status = ?";
    $params[] = $statusFilter;
    $types .= 's';
}
if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $searchWhere = " AND (q.quotation_no LIKE ? OR i.system_ref_no LIKE ? OR i.tender_reference_no LIKE ?";
    if ($canSeeCustomer) $searchWhere .= " OR c.name LIKE ?";
    $searchWhere .= ")";
    $countSql .= $searchWhere;
    $dataSql .= $searchWhere;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    if ($canSeeCustomer) $params[] = $like;
    $types .= $canSeeCustomer ? 'ssss' : 'sss';
}

$countStmt = $mysqli->prepare($countSql);
if ($params) $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['c'];

$perPage = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset = ($page - 1) * $perPage;

$dataSql .= " ORDER BY q.created_at DESC, q.id DESC LIMIT $perPage OFFSET $offset";
$dataStmt = $mysqli->prepare($dataSql);
if ($params) $dataStmt->bind_param($types, ...$params);
$dataStmt->execute();
$rows = $dataStmt->get_result();

$statuses = ['Draft','Sent','Dispatched','Negotiation','Accepted','Rejected','Expired'];
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Quotations</h1>
        <p class="page-subtitle">Customer quotations prepared for inquiries.</p>
    </div>
    <?php if (can('quotes_manage')): ?>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/quotations/create.php" class="btn">+ New Quotation</a>
    </div>
    <?php endif; ?>
</div>

<div class="card">
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1; min-width:150px;">
            <label>Filter by status</label>
            <select name="status" onchange="this.form.requestSubmit()">
                <option value="">All</option>
                <?php foreach ($statuses as $s): ?>
                    <option value="<?= h($s) ?>" <?= $statusFilter === $s ? 'selected' : '' ?>><?= h($s) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex:1; min-width:200px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="<?= $canSeeCustomer ? 'Quotation no, inquiry ref or customer' : 'Quotation no or inquiry ref' ?>">
        </div>
        <div>
            <button class="btn" type="submit" style="margin-top:0;">Search</button>
        </div>
    </form>
</div>

<div class="card" data-search-results>
<table>
    <tr>
        <th>Quotation No</th>
        <th>Rev</th>
        <th>Inquiry</th>
        <?php if ($canSeeCustomer): ?><th>Customer</th><?php endif; ?>
        <th>Quote Date</th>
        <th>Valid Until</th>
        <th>Total</th>
        <th>Status</th>
        <th></th>
    </tr>
    <?php if ($rows->num_rows === 0): ?>
        <tr><td colspan="<?= $canSeeCustomer ? 9 : 8 ?>">No quotations found.</td></tr>
    <?php endif; ?>
    <?php while ($r = $rows->fetch_assoc()): $slug = strtolower(str_replace(' ', '-', $r['status'])); ?>
        <tr>
            <td>
                <a href="<?= APP_URL ?>/quotations/view.php?id=<?= $r['id'] ?>"><?= h($r['quotation_no']) ?></a>
                <?php if (!empty($r['attachment_path'])): ?>
                    <span class="status-pill" style="margin-left:6px;">PDF</span>
                <?php endif; ?>
            </td>
            <td><?= h((string)(int)$r['revision_no']) ?></td>
            <td>
                <div class="ref-title-cell">
                    <span class="inquiry-title"><?= h($r['inquiry_title'] ?: '') ?></span>
                    <span class="ref-number"><?= h($r['system_ref_no'] ?: '-') ?></span>
                </div>
            </td>
            <?php if ($canSeeCustomer): ?><td><?= h(customer_label($r['customer_name'] ?? null)) ?></td><?php endif; ?>
            <td><?= h($r['quote_date']) ?></td>
            <td><?= h($r['validity_until'] ?: '-') ?></td>
            <td class="text-nowrap"><?= h($r['currency']) ?> <?= h(money($r['total_amount'])) ?></td>
            <td><span class="status-pill status-<?= $slug ?>"><?= h($r['status']) ?></span></td>
            <td class="text-nowrap"><a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/quotations/view.php?id=<?= $r['id'] ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>View</a></td>
        </tr>
    <?php endwhile; ?>
</table>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php
    $baseUrl = APP_URL . '/quotations/index.php?';
    $qs = [];
    if ($statusFilter !== '') $qs[] = 'status=' . urlencode($statusFilter);
    if ($searchQuery !== '') $qs[] = 'q=' . urlencode($searchQuery);
    $baseUrl .= implode('&', $qs) . (count($qs) ? '&' : '');

    if ($page > 1): ?>
        <a href="<?= $baseUrl ?>page=<?= $page - 1 ?>">&laquo; Prev</a>
    <?php endif;

    for ($p = max(1, $page - 3); $p <= min($totalPages, $page + 3); $p++): ?>
        <?php if ($p === $page): ?>
            <span class="active"><?= $p ?></span>
        <?php else: ?>
            <a href="<?= $baseUrl ?>page=<?= $p ?>"><?= $p ?></a>
        <?php endif; ?>
    <?php endfor;

    if ($page < $totalPages): ?>
        <a href="<?= $baseUrl ?>page=<?= $page + 1 ?>">Next &raquo;</a>
    <?php endif; ?>
</div>
<?php endif; ?>

<p style="text-align:center; font-size:0.85rem; color:var(--text-muted); margin-top:10px;">
    Showing <?= ($rows->num_rows > 0) ? ($offset + 1) : 0 ?>–<?= $offset + $rows->num_rows ?> of <?= $totalRows ?> quotations
</p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
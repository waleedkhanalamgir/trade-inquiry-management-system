<?php
$pageTitle = 'Costing';
require_once __DIR__ . '/../includes/header.php';
require_can('costing_view');

$searchQuery = trim($_GET['q'] ?? '');
$canSeeCustomer = can('customer_identity');
$params = [];
$types  = '';

$scopeWhere = inquiry_scope($mysqli);
$countSql = "SELECT COUNT(*) AS c FROM costings co
             JOIN inquiries i ON i.id = co.inquiry_id
             LEFT JOIN customers cu ON cu.id = i.customer_id
             WHERE ($scopeWhere)";
$dataSql  = "SELECT co.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, cu.name AS customer_name
             FROM costings co
             JOIN inquiries i ON i.id = co.inquiry_id
             LEFT JOIN customers cu ON cu.id = i.customer_id
             WHERE ($scopeWhere)";

if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $searchWhere = " AND (i.system_ref_no LIKE ? OR i.tender_reference_no LIKE ?";
    if ($canSeeCustomer) $searchWhere .= " OR cu.name LIKE ?";
    $searchWhere .= ")";
    $countSql .= $searchWhere;
    $dataSql  .= $searchWhere;
    $params[] = $like;
    $params[] = $like;
    if ($canSeeCustomer) $params[] = $like;
    $types   .= $canSeeCustomer ? 'sss' : 'ss';
}

$countStmt = $mysqli->prepare($countSql);
if ($params) $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['c'];

$perPage   = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page      = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset    = ($page - 1) * $perPage;

$dataSql .= " ORDER BY co.created_at DESC LIMIT $perPage OFFSET $offset";
$dataStmt = $mysqli->prepare($dataSql);
if ($params) $dataStmt->bind_param($types, ...$params);
$dataStmt->execute();
$rows = $dataStmt->get_result();
?>
<div class="page-header">
    <h1>Costing</h1>
    <?php if (can('costing_manage')): ?>
        <a href="<?= APP_URL ?>/costing/create.php" class="btn">+ New Costing</a>
    <?php endif; ?>
</div>

<div class="card">
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1; min-width:200px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="<?= $canSeeCustomer ? 'Inquiry ref or customer name' : 'Inquiry ref' ?>">
        </div>
        <div>
            <button class="btn" type="submit" style="margin-top:0;">Search</button>
        </div>
    </form>
</div>

<div class="card" data-search-results>
<table>
    <tr>
        <th>Inquiry</th>
        <?php if ($canSeeCustomer): ?><th>Customer</th><?php endif; ?>
        <th>Currency</th>
        <th>Unit Rate</th>
        <th>Total Cost</th>
        <th>ROI</th>
        <th>Factor</th>
        <th></th>
    </tr>
    <?php if ($rows->num_rows === 0): ?>
        <tr><td colspan="<?= $canSeeCustomer ? 8 : 7 ?>">No costings found.</td></tr>
    <?php endif; ?>
    <?php while ($r = $rows->fetch_assoc()): ?>
        <tr>
            <td>
                <a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $r['inquiry_id'] ?>"><?= h($r['system_ref_no']) ?></a>
                <br><small class="text-muted"><?= h($r['inquiry_title']) ?></small>
            </td>
            <?php if ($canSeeCustomer): ?><td><?= h(customer_label($r['customer_name'] ?? null)) ?></td><?php endif; ?>
            <td><?= h($r['currency']) ?></td>
            <td class="text-nowrap"><?= h($r['currency']) ?> <?= money($r['unit_rate']) ?></td>
            <td class="text-nowrap"><?= h($r['currency']) ?> <?= money($r['total_cost']) ?></td>
            <td class="text-nowrap">
                <?= h($r['currency']) ?> <?= money($r['roi']) ?>
                <small class="text-muted">(<?= number_format((float)$r['roi_tc_percent'], 2) ?>%)</small>
            </td>
            <td class="text-nowrap text-right"><strong><?= number_format((float)$r['factor'], 2) ?></strong></td>
            <td class="text-nowrap">
                <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/costing/view.php?id=<?= $r['id'] ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>View</a>
                <?php if (can('costing_manage')): ?>
                    <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/costing/edit.php?id=<?= $r['id'] ?>" style="margin-left:4px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit</a>
                <?php endif; ?>
            </td>
        </tr>
    <?php endwhile; ?>
</table>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php
    $baseUrl = APP_URL . '/costing/index.php?';
    $qs = [];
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
    Showing <?= ($rows->num_rows > 0) ? ($offset + 1) : 0 ?>–<?= $offset + $rows->num_rows ?> of <?= $totalRows ?> costings
</p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

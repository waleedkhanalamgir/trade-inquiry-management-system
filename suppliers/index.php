<?php
$pageTitle = 'Suppliers';
require_once __DIR__ . '/../includes/header.php';
require_can('suppliers_view');

$searchQuery = trim($_GET['q'] ?? '');
$typeFilter = trim($_GET['type'] ?? '');
$params = [];
$types = '';

$countSql = "SELECT COUNT(*) AS c FROM suppliers s WHERE 1=1";
$dataSql = "SELECT s.* FROM suppliers s WHERE 1=1";

if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $countSql .= " AND (s.name LIKE ? OR s.contact_person LIKE ? OR s.country LIKE ?)";
    $dataSql .= " AND (s.name LIKE ? OR s.contact_person LIKE ? OR s.country LIKE ?)";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}
if (in_array($typeFilter, ['Trading Supplier', 'Principal/Manufacturer'], true)) {
    $countSql .= " AND s.supplier_type = ?";
    $dataSql .= " AND s.supplier_type = ?";
    $params[] = $typeFilter;
    $types .= 's';
}

$countStmt = $mysqli->prepare($countSql);
if ($params) $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['c'];

$perPage = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset = ($page - 1) * $perPage;

$dataSql .= " ORDER BY s.name ASC LIMIT $perPage OFFSET $offset";
$dataStmt = $mysqli->prepare($dataSql);
if ($params) $dataStmt->bind_param($types, ...$params);
$dataStmt->execute();
$rows = $dataStmt->get_result();
?>
<div class="page-header">
    <h1>Suppliers</h1>
    <?php if (can('suppliers_manage')): ?>
        <a href="<?= APP_URL ?>/suppliers/create.php" class="btn">+ New Supplier</a>
    <?php endif; ?>
</div>

<div class="card">
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1; min-width:200px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="Name, contact person, or country...">
        </div>
        <div>
            <label>Type</label>
            <select name="type">
                <option value="">All Types</option>
                <option value="Trading Supplier" <?= $typeFilter === 'Trading Supplier' ? 'selected' : '' ?>>Trading Supplier</option>
                <option value="Principal/Manufacturer" <?= $typeFilter === 'Principal/Manufacturer' ? 'selected' : '' ?>>Principal / Manufacturer</option>
            </select>
        </div>
        <div>
            <button class="btn" type="submit" style="margin-top:0;">Search</button>
        </div>
    </form>
</div>

<div class="card" data-search-results>
<table>
    <tr>
        <th>Name</th>
        <th>Type</th>
        <th>Contact Person</th>
        <th>Email</th>
        <th>Country</th>
        <th>Product Categories</th>
        <th class="text-right">RFQs</th>
        <th class="text-right">Quotes</th>
        <th></th>
    </tr>
    <?php if ($rows->num_rows === 0): ?>
        <tr><td colspan="9">No suppliers found.</td></tr>
    <?php endif; ?>
    <?php while ($r = $rows->fetch_assoc()): ?>
        <tr>
            <td><a href="<?= APP_URL ?>/suppliers/view.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a></td>
            <td><span class="badge-pill"><?= h($r['supplier_type'] === 'Principal/Manufacturer' ? 'Principal / Manufacturer' : 'Trading Supplier') ?></span></td>
            <td><?= h($r['contact_person']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['email']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['country']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['product_categories']) ?: '<span class="text-muted">-</span>' ?></td>
            <td class="text-right text-nowrap">
                <?php
                $cntQ = $mysqli->prepare("SELECT COUNT(*) AS c FROM rfqs WHERE supplier_id = ?");
                $cntQ->bind_param('i', $r['id']);
                $cntQ->execute();
                echo (int)$cntQ->get_result()->fetch_assoc()['c'];
                ?>
            </td>
            <td class="text-right text-nowrap">
                <?php
                $cntS = $mysqli->prepare("SELECT COUNT(*) AS c FROM supplier_quotations WHERE supplier_id = ?");
                $cntS->bind_param('i', $r['id']);
                $cntS->execute();
                echo (int)$cntS->get_result()->fetch_assoc()['c'];
                ?>
            </td>
            <td class="text-nowrap">
                <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/suppliers/view.php?id=<?= (int)$r['id'] ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>View</a>
                <?php if (can('suppliers_manage')): ?>
                    / <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/suppliers/edit.php?id=<?= (int)$r['id'] ?>" style="margin-left:4px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit</a>
                <?php endif; ?>
            </td>
        </tr>
    <?php endwhile; ?>
</table>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php
    $baseUrl = APP_URL . '/suppliers/index.php?';
    $qs = [];
    if ($searchQuery !== '') $qs[] = 'q=' . urlencode($searchQuery);
    if ($typeFilter !== '') $qs[] = 'type=' . urlencode($typeFilter);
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
    Showing <?= ($rows->num_rows > 0) ? ($offset + 1) : 0 ?>–<?= $offset + $rows->num_rows ?> of <?= $totalRows ?> suppliers
</p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
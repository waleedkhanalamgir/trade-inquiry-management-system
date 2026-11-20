<?php
$pageTitle = 'Items';
require_once __DIR__ . '/../includes/header.php';
require_can('items_view');

$searchQuery = trim($_GET['q'] ?? '');
$params = [];
$types = '';

$countSql = "SELECT COUNT(*) AS c FROM items i WHERE 1=1";
$dataSql = "SELECT i.* FROM items i WHERE 1=1";

if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $countSql .= " AND (i.name LIKE ? OR i.category LIKE ?)";
    $dataSql .= " AND (i.name LIKE ? OR i.category LIKE ?)";
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}

$countStmt = $mysqli->prepare($countSql);
if ($params) $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['c'];

$perPage = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset = ($page - 1) * $perPage;

$dataSql .= " ORDER BY i.name ASC LIMIT $perPage OFFSET $offset";
$dataStmt = $mysqli->prepare($dataSql);
if ($params) $dataStmt->bind_param($types, ...$params);
$dataStmt->execute();
$rows = $dataStmt->get_result();
?>
<div class="page-header">
    <h1>Items</h1>
    <?php if (can('items_manage')): ?>
        <a href="<?= APP_URL ?>/items/create.php" class="btn">+ New Item</a>
    <?php endif; ?>
</div>

<div class="card">
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1; min-width:200px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="Name or category...">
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
        <th>Specification</th>
        <th>Unit</th>
        <th>Category</th>
        <th class="text-right">Inquiries</th>
        <th></th>
    </tr>
    <?php if ($rows->num_rows === 0): ?>
        <tr><td colspan="6">No items found.</td></tr>
    <?php endif; ?>
    <?php while ($r = $rows->fetch_assoc()): ?>
        <tr>
            <td><?= h($r['name']) ?></td>
            <td><?= h($r['specification']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['unit']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['category']) ?: '<span class="text-muted">-</span>' ?></td>
            <td class="text-right text-nowrap">
                <?php
                $cntQ = $mysqli->prepare("SELECT COUNT(*) AS c FROM inquiry_items WHERE item_id = ?");
                $cntQ->bind_param('i', $r['id']);
                $cntQ->execute();
                echo (int)$cntQ->get_result()->fetch_assoc()['c'];
                ?>
            </td>
            <td class="text-nowrap">
                <?php if (can('items_manage')): ?>
                    <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/items/edit.php?id=<?= (int)$r['id'] ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit</a>
                <?php endif; ?>
            </td>
        </tr>
    <?php endwhile; ?>
</table>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php
    $baseUrl = APP_URL . '/items/index.php?';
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
    Showing <?= ($rows->num_rows > 0) ? ($offset + 1) : 0 ?>–<?= $offset + $rows->num_rows ?> of <?= $totalRows ?> items
</p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
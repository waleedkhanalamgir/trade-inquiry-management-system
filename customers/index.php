<?php
$pageTitle = 'Customers';
require_once __DIR__ . '/../includes/header.php';
require_can('customers_view');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_customer']) && can('customers_delete')) {
    verify_csrf();
    $deleteId = (int)$_POST['delete_customer'];
    if (delete_customer($mysqli, $deleteId)) {
        flash_set('Customer deleted. Its inquiries and orders were kept without a customer.');
    } else {
        flash_set('Customer not found.', 'error');
    }
    $dest = APP_URL . '/customers/index.php';
    if (!empty($_SERVER['QUERY_STRING'])) $dest .= '?' . $_SERVER['QUERY_STRING'];
    header('Location: ' . $dest);
    exit;
}

$searchQuery = trim($_GET['q'] ?? '');
$params = [];
$types = '';

$countSql = "SELECT COUNT(*) AS c FROM customers c WHERE 1=1";
$dataSql = "SELECT c.* FROM customers c WHERE 1=1";

if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $countSql .= " AND (c.name LIKE ? OR c.contact_person LIKE ? OR c.city LIKE ?)";
    $dataSql .= " AND (c.name LIKE ? OR c.contact_person LIKE ? OR c.city LIKE ?)";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

$countStmt = $mysqli->prepare($countSql);
if ($params) $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['c'];

$perPage = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset = ($page - 1) * $perPage;

$dataSql .= " ORDER BY c.name ASC LIMIT $perPage OFFSET $offset";
$dataStmt = $mysqli->prepare($dataSql);
if ($params) $dataStmt->bind_param($types, ...$params);
$dataStmt->execute();
$rows = $dataStmt->get_result();
?>
<div class="page-header">
    <h1>Customers</h1>
    <?php if (can('customers_manage')): ?>
        <a href="<?= APP_URL ?>/customers/create.php" class="btn">+ New Customer</a>
    <?php endif; ?>
</div>

<div class="card">
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1; min-width:200px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="Name, contact person, or city...">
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
        <th>Contact Person</th>
        <th>Email</th>
        <th>Phone</th>
        <th>City / Country</th>
        <th>Department</th>
        <th class="text-right">Inquiries</th>
        <th></th>
    </tr>
    <?php if ($rows->num_rows === 0): ?>
        <tr><td colspan="8">No customers found.</td></tr>
    <?php endif; ?>
    <?php while ($r = $rows->fetch_assoc()): ?>
        <tr>
            <td><a href="<?= APP_URL ?>/customers/view.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a></td>
            <td><?= h($r['contact_person']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['email']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['phone']) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h(implode(', ', array_filter([$r['city'], $r['country']]))) ?: '<span class="text-muted">-</span>' ?></td>
            <td><?= h($r['department']) ?: '<span class="text-muted">-</span>' ?></td>
            <td class="text-right text-nowrap">
                <?php
                $cntQ = $mysqli->prepare("SELECT COUNT(*) AS c FROM inquiries WHERE customer_id = ?");
                $cntQ->bind_param('i', $r['id']);
                $cntQ->execute();
                echo (int)$cntQ->get_result()->fetch_assoc()['c'];
                ?>
            </td>
            <td class="text-nowrap" style="white-space:nowrap;">
                <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/customers/view.php?id=<?= (int)$r['id'] ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>View</a>
                <?php if (can('customers_manage')): ?>
                    <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/customers/edit.php?id=<?= (int)$r['id'] ?>" style="margin-left:4px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit</a>
                <?php endif; ?>
                <?php if (can('customers_delete')): ?>
                    <form method="post" style="display:inline;" onsubmit="return confirm('Permanently delete this customer? Its inquiries and orders will be kept, but will no longer be linked to a customer. This cannot be undone.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="delete_customer" value="<?= (int)$r['id'] ?>">
                        <button class="btn btn-sm btn-danger" type="submit" style="margin-left:4px;">Delete</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endwhile; ?>
</table>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php
    $baseUrl = APP_URL . '/customers/index.php?';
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
    Showing <?= ($rows->num_rows > 0) ? ($offset + 1) : 0 ?>–<?= $offset + $rows->num_rows ?> of <?= $totalRows ?> customers
</p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

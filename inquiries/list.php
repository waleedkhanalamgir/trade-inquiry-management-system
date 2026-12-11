<?php
$pageTitle = 'Inquiries';
require_once __DIR__ . '/../includes/header.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_inquiry']) && can('inquiry_delete')) {
    verify_csrf();
    $deleteId = (int)$_POST['delete_inquiry'];
    $files = delete_inquiry($mysqli, $deleteId);
    delete_inquiry_files($files);
    flash_set('Inquiry and all related records were deleted.');
    $dest = APP_URL . '/inquiries/list.php';
    if (!empty($_SERVER['QUERY_STRING'])) $dest .= '?' . $_SERVER['QUERY_STRING'];
    header('Location: ' . $dest);
    exit;
}

// Staff mark an inquiry assigned to them as being worked on.
$canStartProcessing = can('inquiry_staff_actions') && !can('inquiry_pricing');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['start_processing']) && $canStartProcessing) {
    verify_csrf();
    $startId = (int)$_POST['start_processing'];
    $startUser = (int)$_SESSION['user_id'];
    $startStmt = $mysqli->prepare("SELECT status FROM inquiries WHERE id = ?");
    $startStmt->bind_param('i', $startId);
    $startStmt->execute();
    $startRow = $startStmt->get_result()->fetch_assoc();
    if ($startRow && $startRow['status'] === 'Assigned' && user_can_access_inquiry($mysqli, $startUser, $startId)) {
        advance_inquiry_status($mysqli, $startId, 'Staff Processing', $startUser);
        flash_set('Inquiry moved to Staff Processing.');
    } else {
        flash_set('This inquiry can no longer be moved to Staff Processing.', 'error');
    }
    $dest = APP_URL . '/inquiries/list.php';
    if (!empty($_SERVER['QUERY_STRING'])) $dest .= '?' . $_SERVER['QUERY_STRING'];
    header('Location: ' . $dest);
    exit;
}

$scopeWhere = inquiry_scope($mysqli);
$statusFilter = $_GET['status'] ?? '';
$completionFilter = trim((string)($_GET['completion_result'] ?? ''));
$assignedFilter = (int)($_GET['assigned_to'] ?? 0);
$searchQuery = trim($_GET['q'] ?? '');
// Date range on the inquiry's received/created date; only real YYYY-MM-DD dates are used.
$fromDate = trim($_GET['from'] ?? '');
$toDate = trim($_GET['to'] ?? '');
if ($fromDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) $fromDate = '';
if ($toDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) $toDate = '';
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) [$fromDate, $toDate] = [$toDate, $fromDate];
$canSeeCustomer = can('customer_identity');
$canSeeOriginal = can('inquiry_view_all');

$params = [];
$types = '';

$countSql = "SELECT COUNT(*) AS c FROM inquiries i LEFT JOIN customers c ON c.id = i.customer_id WHERE $scopeWhere";
$dataSql = "SELECT i.*, u.name AS assigned_name, u.email AS assigned_email, c.name AS customer_name, prq.name AS price_requested_name
            FROM inquiries i
            LEFT JOIN users u ON u.id = i.assigned_to
            LEFT JOIN users prq ON prq.id = i.price_requested_by
            LEFT JOIN customers c ON c.id = i.customer_id
            WHERE $scopeWhere";

if ($statusFilter === CANCEL_REQUEST_FILTER) {
    $reqWhere = " AND i.cancel_request_reason IS NOT NULL AND i.cancel_request_reason <> '' AND i.status NOT IN ('Completed','Cancelled','Not Completed by user')";
    $countSql .= $reqWhere;
    $dataSql .= $reqWhere;
} elseif ($statusFilter !== '') {
    $countSql .= " AND i.status = ?";
    $dataSql .= " AND i.status = ?";
    $params[] = $statusFilter;
    $types .= 's';
}
if (in_array($completionFilter, ['Technically Accepted', 'Technically Rejected'], true)) {
    $countSql .= " AND i.completion_result = ?";
    $dataSql .= " AND i.completion_result = ?";
    $params[] = $completionFilter;
    $types .= 's';
} else {
    $completionFilter = '';
}
if ($assignedFilter > 0) {
    $countSql .= " AND (i.assigned_to = ? OR EXISTS (SELECT 1 FROM inquiry_assignments ia WHERE ia.inquiry_id = i.id AND ia.user_id = ?))";
    $dataSql .= " AND (i.assigned_to = ? OR EXISTS (SELECT 1 FROM inquiry_assignments ia WHERE ia.inquiry_id = i.id AND ia.user_id = ?))";
    $params[] = $assignedFilter;
    $params[] = $assignedFilter;
    $types .= 'ii';
}
if ($fromDate !== '') {
    $countSql .= " AND i.created_at >= ?";
    $dataSql .= " AND i.created_at >= ?";
    $params[] = $fromDate . ' 00:00:00';
    $types .= 's';
}
if ($toDate !== '') {
    $countSql .= " AND i.created_at <= ?";
    $dataSql .= " AND i.created_at <= ?";
    $params[] = $toDate . ' 23:59:59';
    $types .= 's';
}
if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $searchWhere = " AND (i.system_ref_no LIKE ? OR i.tender_reference_no LIKE ? OR i.inquiry_title LIKE ?";
    if ($canSeeCustomer) $searchWhere .= " OR c.name LIKE ?";
    if ($canSeeOriginal) $searchWhere .= " OR i.original_inquiry_no LIKE ?";
    $searchWhere .= ")";
    $countSql .= $searchWhere;
    $dataSql .= $searchWhere;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    if ($canSeeCustomer) $params[] = $like;
    if ($canSeeOriginal) $params[] = $like;
    $types .= 'sss' . ($canSeeCustomer ? 's' : '') . ($canSeeOriginal ? 's' : '');
}

$countStmt = $mysqli->prepare($countSql);
if ($params) $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$totalRows = (int)$countStmt->get_result()->fetch_assoc()['c'];

$perPage = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset = ($page - 1) * $perPage;

// IMS list sequence:
// 1 Unassigned Inquiry (Inquiry Received) -> 2 Price Awaiting ->
// 3 Staff Processing (incl. Assigned / Pending Clarification) ->
// 4 Priced (incl. Offer Submitted) -> 5 Completed -> 6 Cancelled ->
// 7 Not Completed by user.
$dataSql .= " ORDER BY CASE
                           WHEN i.status NOT IN ('Completed','Cancelled','Not Completed by user')
                                AND i.assigned_to IS NULL
                                AND NOT EXISTS (SELECT 1 FROM inquiry_assignments ia0 WHERE ia0.inquiry_id = i.id)
                                THEN 1
                           ELSE CASE i.status
                           WHEN 'Inquiry Received'      THEN 1
                           WHEN 'Price Awaiting'        THEN 2
                           WHEN 'Assigned'              THEN 3
                           WHEN 'Staff Processing'      THEN 3
                           WHEN 'Pending Clarification' THEN 3
                           WHEN 'Priced'                THEN 4
                           WHEN 'Offer Submitted'       THEN 4
                           WHEN 'Completed'             THEN 5
                           WHEN 'Cancelled'             THEN 6
                           WHEN 'Not Completed by user' THEN 7
                           ELSE 3 END END,
                       CASE WHEN i.status = 'Assigned' THEN 1 ELSE 0 END,
                       CASE WHEN i.status = 'Inquiry Received' THEN i.created_at END DESC,
                       CASE WHEN i.closing_date IS NULL THEN 1 ELSE 0 END, i.closing_date ASC, i.created_at DESC LIMIT $perPage OFFSET $offset";
$dataStmt = $mysqli->prepare($dataSql);
if ($params) $dataStmt->bind_param($types, ...$params);
$dataStmt->execute();
$rows = $dataStmt->get_result();

$statuses = inquiry_statuses();
$usersList = [];
$uRes = $mysqli->query("SELECT id, name FROM users WHERE is_active = 1 ORDER BY name ASC");
if ($uRes) {
    while ($u = $uRes->fetch_assoc()) {
        $usersList[] = $u;
    }
}
// The original receiving date is admin-only; staff never see the column.
$canSeeReceived = can('inquiry_receiving_date');
$canDelete = can('inquiry_delete');
$canSeeClosingDate = is_admin();
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Inquiries</h1>
        <p class="page-subtitle">Workflow: Inquiry Received → Assigned → Staff Processing → Price Awaiting → Priced → Offer Submitted → Completed</p>
    </div>
    <div class="header-quick-actions">
        <?php if (can('inquiry_create')): ?>
            <a href="<?= APP_URL ?>/inquiries/create.php" class="btn">+ New Inquiry</a>
        <?php endif; ?>
    </div>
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
                <?php if (can('inquiry_cancel') || can('inquiry_cancel_request')): ?>
                    <option value="<?= h(CANCEL_REQUEST_FILTER) ?>" <?= $statusFilter === CANCEL_REQUEST_FILTER ? 'selected' : '' ?>><?= h(CANCEL_REQUEST_FILTER) ?></option>
                <?php endif; ?>
            </select>
        </div>
        <div style="flex:1; min-width:180px;">
            <label>Completion result</label>
            <select name="completion_result" onchange="this.form.requestSubmit()">
                <option value="">All</option>
                <option value="Technically Accepted" <?= $completionFilter === 'Technically Accepted' ? 'selected' : '' ?>>Technically Accepted</option>
                <option value="Technically Rejected" <?= $completionFilter === 'Technically Rejected' ? 'selected' : '' ?>>Technically Rejected</option>
            </select>
        </div>
        <div style="flex:1; min-width:180px;">
            <label>Assigned to</label>
            <select name="assigned_to" class="assigned-to-search" onchange="this.form.requestSubmit()">
                <option value="">All</option>
                <?php foreach ($usersList as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= $assignedFilter === (int)$u['id'] ? 'selected' : '' ?>><?= h($u['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label>From</label>
            <input type="date" name="from" value="<?= h($fromDate) ?>" onchange="this.form.requestSubmit()">
        </div>
        <div>
            <label>To</label>
            <input type="date" name="to" value="<?= h($toDate) ?>" onchange="this.form.requestSubmit()">
        </div>
        <div style="flex:1; min-width:200px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="<?= $canSeeCustomer ? 'Ref no. / title / customer' : 'Ref no. / title' ?>">
        </div>
        <div>
            <button class="btn" type="submit" style="margin-top:0;">Search</button>
        </div>
    </form>
</div>

<div class="card" data-search-results>
<table>
    <tr>
        <th>Title / Ref No.</th>
        <?php if ($canSeeCustomer): ?><th>Customer</th><?php endif; ?>
        <th>Assigned To</th>
        <th>Assignment Closing</th>
        <th>Status</th>
        <?php if ($canSeeClosingDate): ?><th>Closing Date</th><?php endif; ?>
        <?php if ($canSeeReceived): ?><th>Received</th><?php endif; ?>
        <th></th>
    </tr>
    <?php if ($rows->num_rows === 0): ?>
        <tr><td colspan="<?= 5 + ($canSeeCustomer ? 1 : 0) + ($canSeeReceived ? 1 : 0) + ($canSeeClosingDate ? 1 : 0) ?>" class="text-center empty-state">No inquiries found.</td></tr>
    <?php endif; ?>
    <?php while ($r = $rows->fetch_assoc()):
        $d = deadline_status($r['closing_date'], $r['status']);
    ?>
        <tr>
            <td>
                <div class="ref-title-cell">
                    <span class="inquiry-title"><?= h($r['inquiry_title']) ?></span>
                    <span class="ref-number"><?= h(inquiry_ref($r)) ?></span>
                    <?php if ($canSeeOriginal && !empty($r['original_inquiry_no']) && $r['original_inquiry_no'] !== inquiry_ref($r)): ?>
                        <span class="ref-number text-muted">Original: <?= h($r['original_inquiry_no']) ?></span>
                    <?php endif; ?>
                </div>
            </td>
            <?php if ($canSeeCustomer): ?><td><?= h(customer_label($r['customer_name'] ?? null)) ?></td><?php endif; ?>
            <td><?php
                $aid = (int)$r['id'];
                $alist = [];
                $aa = $mysqli->prepare("SELECT u.name FROM inquiry_assignments ia JOIN users u ON u.id = ia.user_id WHERE ia.inquiry_id = ? ORDER BY u.name");
                $aa->bind_param('i', $aid);
                $aa->execute();
                $aar = $aa->get_result();
                while ($x = $aar->fetch_assoc()) $alist[] = $x['name'];
                if (empty($alist) && !empty($r['assigned_name'])) $alist[] = $r['assigned_name'];
                echo !empty($alist) ? h(implode(', ', $alist)) : 'Unassigned';
            ?></td>
            <td><?= !empty($r['assignment_closing_date']) ? h(date('d M Y H:i', strtotime($r['assignment_closing_date']))) : '-' ?></td>
            <td>
                <span class="status-pill <?= status_class($r['status']) ?>"><?= h($r['status']) ?></span>
                <?php if (!empty($r['completion_result'])): ?>
                    <span class="status-pill <?= $r['completion_result'] === 'Technically Accepted' ? 'status-completed' : 'status-cancelled' ?>" style="display:inline-block; margin-top:4px;"><?= h($r['completion_result']) ?></span>
                <?php endif; ?>
                <?php if ($r['status'] === 'Price Awaiting' && !empty($r['price_requested_name'])): ?>
                    <small style="display:block; margin-top:4px;">by <?= h($r['price_requested_name']) ?></small>
                <?php endif; ?>
                <?php if (trim((string)($r['cancel_request_reason'] ?? '')) !== '' && is_open_status($r['status'])): ?>
                    <span class="status-pill status-cancelled" style="display:inline-block; margin-top:4px;" title="<?= h($r['cancel_request_reason']) ?>">Cancellation requested</span>
                <?php endif; ?>
            </td>
            <?php if ($canSeeClosingDate): ?><td><span class="<?= $d['class'] ?>"><?= $r['closing_date'] ? h(date('d M Y', strtotime($r['closing_date']))) : $d['label'] ?></span></td><?php endif; ?>
            <?php if ($canSeeReceived): ?><td><?= h($r['receiving_date']) ?></td><?php endif; ?>
            <td class="text-nowrap">
                <a class="btn btn-sm btn-primary" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $r['id'] ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>View</a>
                <?php if ($canStartProcessing && $r['status'] === 'Assigned'): ?>
                <form method="post" style="display:inline;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="start_processing" value="<?= (int)$r['id'] ?>">
                    <button class="btn btn-sm btn-primary" type="submit">Staff Processing</button>
                </form>
                <?php endif; ?>
                <?php if ($canDelete): ?>
                <form method="post" style="display:inline;" onsubmit="return confirm('Permanently delete this inquiry and ALL related records (items, notes, RFQs, supplier quotes, quotations, costing, tenders and orders)? This cannot be undone.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="delete_inquiry" value="<?= (int)$r['id'] ?>">
                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endwhile; ?>
</table>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <?php
    $baseUrl = APP_URL . '/inquiries/list.php?';
    $qs = [];
    if ($statusFilter !== '') $qs[] = 'status=' . urlencode($statusFilter);
    if ($assignedFilter > 0) $qs[] = 'assigned_to=' . (int)$assignedFilter;
    if ($fromDate !== '') $qs[] = 'from=' . urlencode($fromDate);
    if ($toDate !== '') $qs[] = 'to=' . urlencode($toDate);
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
    Showing <?= ($rows->num_rows > 0) ? ($offset + 1) : 0 ?>–<?= $offset + $rows->num_rows ?> of <?= $totalRows ?> inquiries
</p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
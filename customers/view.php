<?php
$pageTitle = 'Customer Details';
require_once __DIR__ . '/../includes/header.php';
require_can('customers_view');

$id = (int)($_GET['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM customers WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();
if (!$customer) { not_found('Customer'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_customer']) && can('customers_delete')) {
    verify_csrf();
    if (delete_customer($mysqli, $id)) {
        flash_set('Customer deleted. Its inquiries and orders were kept without a customer.');
    } else {
        flash_set('Customer not found.', 'error');
    }
    header('Location: ' . APP_URL . '/customers/index.php');
    exit;
}

// Staff only see the inquiries assigned to them on the customer record - the
// customer's other inquiries (other people's work) are not listed.
$scopeWhere = inquiry_scope($mysqli);
$canSeeReceived = can('inquiry_receiving_date');
$inquiries = $mysqli->prepare("SELECT i.id, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no, i.inquiry_title, i.receiving_date, i.status, i.sales_value, i.currency
                               FROM inquiries i WHERE i.customer_id = ? AND ($scopeWhere) ORDER BY i.created_at DESC");
$inquiries->bind_param('i', $id);
$inquiries->execute();
$inquiryRows = $inquiries->get_result();

?>
<div class="page-header">
    <h1><?= h($customer['name']) ?></h1>
    <div class="header-quick-actions">
        <?php if (can('customers_manage')): ?>
            <a href="<?= APP_URL ?>/customers/edit.php?id=<?= $id ?>" class="btn">+ Edit Customer</a>
        <?php endif; ?>
        <?php if (can('customers_delete')): ?>
            <form method="post" style="display:inline;" onsubmit="return confirm('Permanently delete this customer? Its inquiries and orders will be kept, but will no longer be linked to a customer. This cannot be undone.');">
                <?= csrf_field() ?>
                <input type="hidden" name="delete_customer" value="<?= $id ?>">
                <button class="btn btn-danger" type="submit">Delete Customer</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <table>
        <tr><th>Contact Person</th><td><?= h($customer['contact_person']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Email</th><td><?= h($customer['email']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Phone</th><td><?= h($customer['phone']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Department</th><td><?= h($customer['department']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>City</th><td><?= h($customer['city']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Country</th><td><?= h($customer['country']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Address</th><td><?= h($customer['address']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Notes</th><td><?= h($customer['notes']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Added On</th><td><?= h(date('d M Y H:i', strtotime($customer['created_at']))) ?></td></tr>
    </table>
</div>

<div class="card">
    <h2 style="margin-top:0;">Past Inquiries</h2>
    <table>
        <tr>
            <th>Ref No.</th>
            <th>Title</th>
            <?php if ($canSeeReceived): ?><th>Receiving Date</th><?php endif; ?>
            <th>Status</th>
            <th class="text-right">Sales Value</th>
        </tr>
        <?php if ($inquiryRows->num_rows === 0): ?>
            <tr><td colspan="<?= $canSeeReceived ? 5 : 4 ?>"><span class="text-muted">No inquiries found for this customer.</span></td></tr>
        <?php endif; ?>
        <?php while ($r = $inquiryRows->fetch_assoc()): ?>
            <tr>
                <td><a href="<?= APP_URL ?>/inquiries/view.php?id=<?= (int)$r['id'] ?? '' ?>"><?= h($r['system_ref_no']) ?></a></td>
                <td><?= h($r['inquiry_title']) ?></td>
                <?php if ($canSeeReceived): ?><td><?= h(date('d M Y', strtotime($r['receiving_date']))) ?></td><?php endif; ?>
                <td><span class="status-pill"><?= h($r['status']) ?></span></td>
                <td class="text-right text-nowrap"><?= $r['sales_value'] !== null ? h(number_format((float)$r['sales_value'], 2)) . ' ' . h($r['currency']) : '<span class="text-muted">-</span>' ?></td>
            </tr>
        <?php endwhile; ?>
    </table>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
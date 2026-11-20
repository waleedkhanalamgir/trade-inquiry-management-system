<?php
$pageTitle = 'Supplier Details';
require_once __DIR__ . '/../includes/header.php';
require_can('suppliers_view');

$id = (int)($_GET['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM suppliers WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$supplier = $stmt->get_result()->fetch_assoc();
if (!$supplier) { not_found('Supplier'); }

$rfqs = $mysqli->prepare("SELECT r.rfq_no, r.sent_date, r.due_date, r.status, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no
                          FROM rfqs r
                          LEFT JOIN inquiries i ON i.id = r.inquiry_id
                          WHERE r.supplier_id = ? ORDER BY r.created_at DESC");
$rfqs->bind_param('i', $id);
$rfqs->execute();
$rfqRows = $rfqs->get_result();

$quotations = $mysqli->prepare("SELECT sq.item_name, sq.quantity, sq.quoted_price, sq.currency, sq.price_basis, sq.origin, sq.quoted_at
                                FROM supplier_quotations sq
                                WHERE sq.supplier_id = ? ORDER BY sq.quoted_at DESC");
$quotations->bind_param('i', $id);
$quotations->execute();
$quotationRows = $quotations->get_result();
?>
<div class="page-header">
    <h1><?= h($supplier['name']) ?> <span class="badge-pill"><?= h($supplier['supplier_type'] === 'Principal/Manufacturer' ? 'Principal / Manufacturer' : 'Trading Supplier') ?></span></h1>
    <?php if (can('suppliers_manage')): ?>
        <a href="<?= APP_URL ?>/suppliers/edit.php?id=<?= $id ?>" class="btn">+ Edit Supplier</a>
    <?php endif; ?>
</div>

<div class="card">
    <table>
        <tr><th>Contact Person</th><td><?= h($supplier['contact_person']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Email</th><td><?= h($supplier['email']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Phone</th><td><?= h($supplier['phone']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Country</th><td><?= h($supplier['country']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Product Categories</th><td><?= h($supplier['product_categories']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Website</th><td><?= h($supplier['website']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Address</th><td><?= h($supplier['address']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Notes</th><td><?= h($supplier['notes']) ?: '<span class="text-muted">-</span>' ?></td></tr>
        <tr><th>Added On</th><td><?= h(date('d M Y H:i', strtotime($supplier['created_at']))) ?></td></tr>
    </table>
</div>

<div class="card">
    <h2 style="margin-top:0;">Past RFQs</h2>
    <table>
        <tr>
            <th>RFQ No.</th>
            <th>Related Inquiry</th>
            <th>Sent Date</th>
            <th>Due Date</th>
            <th>Status</th>
        </tr>
        <?php if ($rfqRows->num_rows === 0): ?>
            <tr><td colspan="5"><span class="text-muted">No RFQs found for this supplier.</span></td></tr>
        <?php endif; ?>
        <?php while ($r = $rfqRows->fetch_assoc()): ?>
            <tr>
                <td><?= h($r['rfq_no']) ?></td>
                <td><?= h($r['system_ref_no']) ?: '<span class="text-muted">-</span>' ?></td>
                <td><?= $r['sent_date'] ? h(date('d M Y', strtotime($r['sent_date']))) : '<span class="text-muted">-</span>' ?></td>
                <td><?= $r['due_date'] ? h(date('d M Y', strtotime($r['due_date']))) : '<span class="text-muted">-</span>' ?></td>
                <td><span class="status-pill"><?= h($r['status']) ?></span></td>
            </tr>
        <?php endwhile; ?>
    </table>
</div>

<div class="card">
    <h2 style="margin-top:0;">Past Quotations</h2>
    <table>
        <tr>
            <th>Item</th>
            <th class="text-right">Qty</th>
            <th class="text-right">Quoted Price</th>
            <th>Price Basis</th>
            <th>Origin</th>
            <th>Quoted At</th>
        </tr>
        <?php if ($quotationRows->num_rows === 0): ?>
            <tr><td colspan="6"><span class="text-muted">No quotations recorded for this supplier.</span></td></tr>
        <?php endif; ?>
        <?php while ($r = $quotationRows->fetch_assoc()): ?>
            <tr>
                <td><?= h($r['item_name']) ?></td>
                <td class="text-right text-nowrap"><?= h(number_format((float)$r['quantity'], 3)) ?></td>
                <td class="text-right text-nowrap"><?= h(number_format((float)$r['quoted_price'], 2)) . ' ' . h($r['currency']) ?></td>
                <td><?= h($r['price_basis']) ?: '<span class="text-muted">-</span>' ?></td>
                <td><?= h($r['origin']) ?: '<span class="text-muted">-</span>' ?></td>
                <td><?= h(date('d M Y H:i', strtotime($r['quoted_at']))) ?></td>
            </tr>
        <?php endwhile; ?>
    </table>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
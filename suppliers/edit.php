<?php
$pageTitle = 'Edit Supplier';
require_once __DIR__ . '/../includes/header.php';
require_can('suppliers_manage');

$errors = [];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM suppliers WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$supplier = $stmt->get_result()->fetch_assoc();
if (!$supplier) { not_found('Supplier'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name               = trim($_POST['name'] ?? '');
    $supplier_type      = $_POST['supplier_type'] ?? 'Trading Supplier';
    $contact_person     = trim($_POST['contact_person'] ?? '');
    $email              = trim($_POST['email'] ?? '');
    $phone              = trim($_POST['phone'] ?? '');
    $address            = trim($_POST['address'] ?? '');
    $country            = trim($_POST['country'] ?? '');
    $product_categories = trim($_POST['product_categories'] ?? '');
    $website            = trim($_POST['website'] ?? '');
    $notes              = trim($_POST['notes'] ?? '');

    if ($name === '') $errors[] = 'Supplier name is required.';
    if (!in_array($supplier_type, ['Trading Supplier', 'Principal/Manufacturer'], true)) $errors[] = 'Invalid supplier type.';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email address.';

    if (empty($errors)) {
        $stmt = $mysqli->prepare("UPDATE suppliers SET
            name=?, supplier_type=?, contact_person=?, email=?, phone=?, address=?,
            country=?, product_categories=?, website=?, notes=?
            WHERE id=?");
        $stmt->bind_param('ssssssssssi',
            $name, $supplier_type, $contact_person, $email, $phone, $address,
            $country, $product_categories, $website, $notes, $id);
        $stmt->execute();
        flash_set('Supplier updated successfully.');
        header('Location: ' . APP_URL . '/suppliers/view.php?id=' . $id);
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit Supplier: <?= h($supplier['name']) ?></h1>
        <p class="page-subtitle">Update the details of this supplier.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/suppliers/view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to Supplier
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
            Supplier Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Supplier Name <span class="req">*</span></label>
                <input type="text" name="name" value="<?= h($supplier['name']) ?>" required>
            </div>
            <div class="field">
                <label>Type <span class="req">*</span></label>
                <select name="supplier_type" required>
                    <option value="Trading Supplier" <?= ($supplier['supplier_type'] === 'Trading Supplier') ? 'selected' : '' ?>>Trading Supplier</option>
                    <option value="Principal/Manufacturer" <?= ($supplier['supplier_type'] === 'Principal/Manufacturer') ? 'selected' : '' ?>>Principal / Manufacturer</option>
                </select>
            </div>
            <div class="field">
                <label>Contact Person</label>
                <input type="text" name="contact_person" value="<?= h($supplier['contact_person']) ?>">
            </div>
            <div class="field">
                <label>Email</label>
                <input type="email" name="email" value="<?= h($supplier['email']) ?>">
            </div>
            <div class="field">
                <label>Phone</label>
                <input type="text" name="phone" value="<?= h($supplier['phone']) ?>">
            </div>
            <div class="field">
                <label>Country</label>
                <input type="text" name="country" value="<?= h($supplier['country']) ?>">
            </div>
            <div class="field field-full">
                <label>Product Categories</label>
                <input type="text" name="product_categories" value="<?= h($supplier['product_categories']) ?>" placeholder="Comma separated, e.g. Medical Equipment, Disposables">
            </div>
            <div class="field field-full">
                <label>Website</label>
                <input type="text" name="website" value="<?= h($supplier['website']) ?>">
            </div>
            <div class="field field-full">
                <label>Address</label>
                <input type="text" name="address" value="<?= h($supplier['address']) ?>">
            </div>
            <div class="field field-full">
                <label>Notes</label>
                <textarea name="notes"><?= h($supplier['notes']) ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Save Changes</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/suppliers/view.php?id=<?= $id ?>">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
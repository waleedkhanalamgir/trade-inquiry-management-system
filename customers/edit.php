<?php
$pageTitle = 'Edit Customer';
require_once __DIR__ . '/../includes/header.php';
require_can('customers_manage');

$errors = [];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM customers WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();
if (!$customer) { not_found('Customer'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name           = trim($_POST['name'] ?? '');
    $contact_person = trim($_POST['contact_person'] ?? '');
    $email          = trim($_POST['email'] ?? '');
    $phone          = trim($_POST['phone'] ?? '');
    $address        = trim($_POST['address'] ?? '');
    $city           = trim($_POST['city'] ?? '');
    $country        = trim($_POST['country'] ?? '');
    $department     = trim($_POST['department'] ?? '');
    $notes          = trim($_POST['notes'] ?? '');

    if ($name === '') $errors[] = 'Customer name is required.';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email address.';

    if (empty($errors)) {
        $stmt = $mysqli->prepare("UPDATE customers SET
            name=?, contact_person=?, email=?, phone=?, address=?,
            city=?, country=?, department=?, notes=?
            WHERE id=?");
        $stmt->bind_param('sssssssssi',
            $name, $contact_person, $email, $phone, $address,
            $city, $country, $department, $notes, $id);
        $stmt->execute();
        flash_set('Customer updated successfully.');
        header('Location: ' . APP_URL . '/customers/view.php?id=' . $id);
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit Customer: <?= h($customer['name']) ?></h1>
        <p class="page-subtitle">Update the details of this customer.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/customers/view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to Customer
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            Customer Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Customer Name <span class="req">*</span></label>
                <input type="text" name="name" value="<?= h($customer['name']) ?>" required>
            </div>
            <div class="field">
                <label>Contact Person</label>
                <input type="text" name="contact_person" value="<?= h($customer['contact_person']) ?>">
            </div>
            <div class="field">
                <label>Email</label>
                <input type="email" name="email" value="<?= h($customer['email']) ?>">
            </div>
            <div class="field">
                <label>Phone</label>
                <input type="text" name="phone" value="<?= h($customer['phone']) ?>">
            </div>
            <div class="field">
                <label>Department</label>
                <input type="text" name="department" value="<?= h($customer['department']) ?>">
            </div>
            <div class="field">
                <label>City</label>
                <input type="text" name="city" value="<?= h($customer['city']) ?>">
            </div>
            <div class="field">
                <label>Country</label>
                <input type="text" name="country" value="<?= h($customer['country']) ?>">
            </div>
            <div class="field field-full">
                <label>Address</label>
                <input type="text" name="address" value="<?= h($customer['address']) ?>">
            </div>
            <div class="field field-full">
                <label>Notes</label>
                <textarea name="notes"><?= h($customer['notes']) ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Save Changes</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/customers/view.php?id=<?= $id ?>">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
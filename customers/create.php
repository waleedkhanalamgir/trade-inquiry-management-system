<?php
$pageTitle = 'New Customer';
require_once __DIR__ . '/../includes/header.php';
require_can('customers_manage');

$errors = [];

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
        $stmt = $mysqli->prepare("INSERT INTO customers
            (name, contact_person, email, phone, address, city, country, department, notes, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param('sssssssssi',
            $name, $contact_person, $email, $phone, $address,
            $city, $country, $department, $notes, $_SESSION['user_id']);
        $stmt->execute();
        $newId = $mysqli->insert_id;

        flash_set('Customer created.');
        header('Location: ' . APP_URL . '/customers/view.php?id=' . $newId);
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">New Customer</h1>
        <p class="page-subtitle">Register a new customer in the master data.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/customers/index.php" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post">
    <?= csrf_field() ?>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            Customer Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Customer Name <span class="req">*</span></label>
                <input type="text" name="name" value="<?= h($_POST['name'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Contact Person</label>
                <input type="text" name="contact_person" value="<?= h($_POST['contact_person'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Email</label>
                <input type="email" name="email" value="<?= h($_POST['email'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Phone</label>
                <input type="text" name="phone" value="<?= h($_POST['phone'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Department</label>
                <input type="text" name="department" value="<?= h($_POST['department'] ?? '') ?>">
            </div>
            <div class="field">
                <label>City</label>
                <input type="text" name="city" value="<?= h($_POST['city'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Country</label>
                <input type="text" name="country" value="<?= h($_POST['country'] ?? '') ?>">
            </div>
            <div class="field field-full">
                <label>Address</label>
                <input type="text" name="address" value="<?= h($_POST['address'] ?? '') ?>">
            </div>
            <div class="field field-full">
                <label>Notes</label>
                <textarea name="notes"><?= h($_POST['notes'] ?? '') ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Create Customer</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/customers/index.php">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
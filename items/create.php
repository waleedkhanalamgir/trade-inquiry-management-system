<?php
$pageTitle = 'New Item';
require_once __DIR__ . '/../includes/header.php';
require_can('items_manage');

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name          = trim($_POST['name'] ?? '');
    $specification = trim($_POST['specification'] ?? '');
    $unit          = trim($_POST['unit'] ?? '');
    $category      = trim($_POST['category'] ?? '');

    if ($name === '') $errors[] = 'Item name is required.';

    if (empty($errors)) {
        $stmt = $mysqli->prepare("INSERT INTO items (name, specification, unit, category, created_by)
                                  VALUES (?,?,?,?,?)");
        $stmt->bind_param('ssssi', $name, $specification, $unit, $category, $_SESSION['user_id']);
        $stmt->execute();

        flash_set('Item created.');
        header('Location: ' . APP_URL . '/items/index.php');
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">New Item</h1>
        <p class="page-subtitle">Add a new product to the item master.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/items/index.php" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post">
    <?= csrf_field() ?>

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="2" x2="12" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            Item Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Item Name <span class="req">*</span></label>
                <input type="text" name="name" value="<?= h($_POST['name'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Unit</label>
                <input type="text" name="unit" value="<?= h($_POST['unit'] ?? '') ?>" placeholder="e.g. Box, Unit, Set">
            </div>
            <div class="field">
                <label>Category</label>
                <input type="text" name="category" value="<?= h($_POST['category'] ?? '') ?>">
            </div>
            <div class="field field-full">
                <label>Specification</label>
                <textarea name="specification"><?= h($_POST['specification'] ?? '') ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Create Item</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/items/index.php">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
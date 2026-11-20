<?php
$pageTitle = 'Edit Item';
require_once __DIR__ . '/../includes/header.php';
require_can('items_manage');

$errors = [];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM items WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$item = $stmt->get_result()->fetch_assoc();
if (!$item) { not_found('Item'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name          = trim($_POST['name'] ?? '');
    $specification = trim($_POST['specification'] ?? '');
    $unit          = trim($_POST['unit'] ?? '');
    $category      = trim($_POST['category'] ?? '');

    if ($name === '') $errors[] = 'Item name is required.';

    if (empty($errors)) {
        $stmt = $mysqli->prepare("UPDATE items SET name=?, specification=?, unit=?, category=? WHERE id=?");
        $stmt->bind_param('ssssi', $name, $specification, $unit, $category, $id);
        $stmt->execute();
        flash_set('Item updated successfully.');
        header('Location: ' . APP_URL . '/items/index.php');
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit Item: <?= h($item['name']) ?></h1>
        <p class="page-subtitle">Update the details of this item.</p>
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
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="form-section">
        <h2 class="form-section-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="2" x2="12" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            Item Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Item Name <span class="req">*</span></label>
                <input type="text" name="name" value="<?= h($item['name']) ?>" required>
            </div>
            <div class="field">
                <label>Unit</label>
                <input type="text" name="unit" value="<?= h($item['unit']) ?>" placeholder="e.g. Box, Unit, Set">
            </div>
            <div class="field">
                <label>Category</label>
                <input type="text" name="category" value="<?= h($item['category']) ?>">
            </div>
            <div class="field field-full">
                <label>Specification</label>
                <textarea name="specification"><?= h($item['specification']) ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Save Changes</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/items/index.php">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
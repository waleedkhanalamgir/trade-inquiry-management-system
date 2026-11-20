<?php
$pageTitle = 'Notification Templates';
$settingActive = 'templates';
require_once __DIR__ . '/../includes/settings_header.php';

$errors = [];
$editId = null;

if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $tplId = (int)$_POST['tpl_id'];
    $subject = trim($_POST['subject'] ?? '');
    $body = trim($_POST['body'] ?? '');

    if ($subject === '') $errors[] = 'Subject is required.';
    if ($body === '') $errors[] = 'Body is required.';

    if (empty($errors)) {
        $stmt = $mysqli->prepare("UPDATE notification_templates SET subject=?, body=? WHERE id=?");
        $stmt->bind_param('ssi', $subject, $body, $tplId);
        $stmt->execute();
        flash_set('Template updated successfully.');
        header('Location: ' . APP_URL . '/notifications/manage.php');
        exit;
    }
}

$templates = $mysqli->query("SELECT * FROM notification_templates ORDER BY id ASC");
$editTpl = null;
if ($editId) {
    $editStmt = $mysqli->prepare("SELECT * FROM notification_templates WHERE id = ?");
    $editStmt->bind_param('i', $editId);
    $editStmt->execute();
    $editTpl = $editStmt->get_result()->fetch_assoc();
}
?>
<h1>Notification Templates</h1>
<p>Manage the email and in-app notification templates. Use <code>{placeholder}</code> syntax for dynamic values.</p>

<?php if ($editTpl): ?>
<div class="card">
    <h2>Edit Template: <?= h($editTpl['code']) ?></h2>
    <p><strong>Available placeholders for this template:</strong>
    <?php
    $placeholders = [
        'assignment' => '{system_ref_no}, {deadline}, {staff_name}',
        'work_completed' => '{system_ref_no}, {staff_name}',
        'price_requested' => '{system_ref_no}, {staff_name}',
        'pricing_authorized' => '{system_ref_no}, {authorized_price}, {currency}, {unit}, {pricing_instructions}',
        'offer_submitted' => '{system_ref_no}, {staff_name}',
        'completed' => '{system_ref_no}, {admin_name}',
        'cancelled' => '{system_ref_no}, {staff_name}, {reason}',
        'reminder_3d' => '{system_ref_no}, {staff_name}, {deadline}',
        'reminder_2d' => '{system_ref_no}, {staff_name}, {deadline}',
        'reminder_48h' => '{system_ref_no}, {staff_name}',
    ];
    echo h($placeholders[$editTpl['code']] ?? 'None');
    ?>
    </p>
    <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="tpl_id" value="<?= $editTpl['id'] ?>">
        <label>Subject</label>
        <input type="text" name="subject" value="<?= h($editTpl['subject']) ?>" required>
        <label>Body</label>
        <textarea name="body" required style="min-height:150px;"><?= h($editTpl['body']) ?></textarea>
        <button class="btn" type="submit">Save Template</button>
        <a href="<?= APP_URL ?>/notifications/manage.php" class="btn btn-secondary">Cancel</a>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h2>All Templates</h2>
    <table>
        <tr><th>Code</th><th>Subject</th><th>Body (preview)</th><th>Action</th></tr>
        <?php while ($t = $templates->fetch_assoc()): ?>
            <tr>
                <td><strong><?= h($t['code']) ?></strong></td>
                <td><?= h($t['subject']) ?></td>
                <td style="max-width:400px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= h(substr($t['body'], 0, 80)) ?>...</td>
                <td><a href="<?= APP_URL ?>/notifications/manage.php?edit=<?= $t['id'] ?>" class="btn btn-sm"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit</a></td>
            </tr>
        <?php endwhile; ?>
    </table>
</div>

<?php require_once __DIR__ . '/../includes/settings_footer.php'; ?>

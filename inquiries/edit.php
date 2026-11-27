<?php
$pageTitle = 'Edit Inquiry';
require_once __DIR__ . '/../includes/header.php';
require_can('inquiry_edit');

$errors = [];
$me = current_user();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM inquiries WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$inquiry = $stmt->get_result()->fetch_assoc();
if (!$inquiry) { not_found('Inquiry'); }

// Row-level access: staff may only edit inquiries assigned to them.
if (!can('inquiry_view_all') && (int)$inquiry['assigned_to'] !== (int)$me['id'] && !user_can_access_inquiry($mysqli, (int)$me['id'], $id)) {
    http_response_code(403);
    die('You do not have access to this inquiry.');
}

$isAdmin = can('inquiry_view_all');
$canSeeBuyer    = can('inquiry_buyer_details');    // buyer contact name / email / phone
$canSeeCustomer = can('customer_identity');        // customer / client name
$canSeeReceived = can('inquiry_receiving_date');   // the original inquiry receiving date
$customers = $mysqli->query("SELECT id, name, country FROM customers ORDER BY name");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $original_inquiry_no = $isAdmin ? trim($_POST['original_inquiry_no'] ?? '') : $inquiry['original_inquiry_no'];
    $inquiry_type      = trim($_POST['inquiry_type'] ?? '') !== '' ? trim($_POST['inquiry_type']) : null;
    $product_category  = trim($_POST['product_category'] ?? '');
    // The receiving date is admin-only: staff never see it and can never
    // change it, so the stored value is carried over untouched.
    $receiving_date    = $canSeeReceived ? ($_POST['receiving_date'] ?? '') : $inquiry['receiving_date'];
    $inquiry_title     = trim($_POST['inquiry_title'] ?? '');
    $description       = trim($_POST['description'] ?? '');
    $department        = trim($_POST['department'] ?? '');
    $tender_reference_no = $isAdmin ? trim($_POST['tender_reference_no'] ?? '') : $inquiry['tender_reference_no'];
    // The customer is admin-only: staff keep whatever is already on file.
    $customer_id       = $canSeeCustomer ? (int)($_POST['customer_id'] ?? 0) : (int)$inquiry['customer_id'];
    // Buyer contact details are admin-only: for anyone else the values already
    // on file are kept, whatever the form posted.
    $buyer_contact_person = $canSeeBuyer ? trim($_POST['buyer_contact_person'] ?? '') : ($inquiry['buyer_contact_person'] ?? '');
    $buyer_email       = $canSeeBuyer ? trim($_POST['buyer_email'] ?? '') : ($inquiry['buyer_email'] ?? '');
    $buyer_phone       = $canSeeBuyer ? trim($_POST['buyer_phone'] ?? '') : ($inquiry['buyer_phone'] ?? '');
    $closing_date      = $_POST['closing_date'] ?? '';
    $currency          = trim($_POST['currency'] ?? 'USD');

    if ($inquiry_title === '') $errors[] = 'Inquiry title is required.';
    if (!$receiving_date) $errors[] = 'Receiving date is required.';
    if ($canSeeCustomer && !$customer_id) $errors[] = 'Please select a customer.';
    if ($buyer_email !== '' && !filter_var($buyer_email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Buyer email is not valid.';

    // The original number is admin-only, so it never replaces the reference
    // that staff see.
    $newSystemRef = $inquiry['system_ref_no'];
    if ($isAdmin && $original_inquiry_no !== '' && $original_inquiry_no !== $inquiry['original_inquiry_no']) {
        $refCheck = $mysqli->prepare("SELECT id FROM inquiries WHERE original_inquiry_no = ? AND id != ?");
        $refCheck->bind_param('si', $original_inquiry_no, $id);
        $refCheck->execute();
        if ($refCheck->get_result()->num_rows > 0) {
            $errors[] = 'That original inquiry number is already used by another inquiry.';
        }
    }

    $attachmentPath = $inquiry['attachment_path'];
    $removals = posted_removals();
    $uploaded = attachments_upload(posted_files('attachment'), 'attachments', INQUIRY_ATTACHMENT_EXTS, MAX_ATTACHMENT_BYTES, attachments_kept_count($mysqli, 'attachment', $id, $removals));
    $errors = array_merge($errors, $uploaded['errors']);

    if (empty($errors)) {
        $stmt = $mysqli->prepare("UPDATE inquiries SET
            system_ref_no=?, original_inquiry_no=?, inquiry_type=?, product_category=?, receiving_date=?,
            inquiry_title=?, description=?, department=?, tender_reference_no=?, customer_id=?,
            buyer_contact_person=?, buyer_email=?, buyer_phone=?, attachment_path=?,
            closing_date=?, currency=?
            WHERE id=?");
        $closingDateSql = $closing_date !== '' ? date('Y-m-d H:i:s', strtotime($closing_date)) : null;
        $stmt->bind_param('sssssssssissssssi',
            $newSystemRef, $original_inquiry_no, $inquiry_type, $product_category, $receiving_date,
            $inquiry_title, $description, $department, $tender_reference_no, $customer_id,
            $buyer_contact_person, $buyer_email, $buyer_phone, $attachmentPath,
            $closingDateSql, $currency, $id);
        $stmt->execute();
        attachments_remove($mysqli, 'attachment', $id, $removals);
        attachments_link($mysqli, 'attachment', $id, $uploaded['files'], (int)$_SESSION['user_id']);
        flash_set('Inquiry updated successfully.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Edit Inquiry: <?= h(inquiry_ref($inquiry)) ?></h1>
        <p class="page-subtitle">Update the details of this inquiry.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">Back to Inquiry</a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="form-section">
        <h2 class="form-section-title">Inquiry Details</h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Inquiry Title / Name <span class="req">*</span></label>
                <input type="text" name="inquiry_title" value="<?= h($inquiry['inquiry_title']) ?>" required>
            </div>
            <?php if ($canSeeCustomer): ?>
            <div class="field">
                <label>Customer <span class="req">*</span></label>
                <select name="customer_id" required>
                    <option value="">-- Select Customer --</option>
                    <?php while ($c = $customers->fetch_assoc()): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= (int)$inquiry['customer_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?><?= $c['country'] ? ' — ' . h($c['country']) : '' ?></option>
                    <?php endwhile; ?>
                </select>
            </div>
            <?php else: ?>
                <input type="hidden" name="customer_id" value="<?= (int)$inquiry['customer_id'] ?>">
            <?php endif; ?>
            <?php if ($canSeeReceived): ?>
            <div class="field">
                <label>Receiving Date <span class="req">*</span></label>
                <input type="date" name="receiving_date" value="<?= h($inquiry['receiving_date']) ?>" required>
            </div>
            <?php endif; ?>
            <div class="field">
                <label>Inquiry Type</label>
                <select name="inquiry_type">
                    <option value="">-- Select --</option>
                    <option value="C&F" <?= ($inquiry['inquiry_type'] ?? '') === 'C&F' ? 'selected' : '' ?>>C&amp;F</option>
                    <option value="FOR" <?= ($inquiry['inquiry_type'] ?? '') === 'FOR' ? 'selected' : '' ?>>FOR</option>
                </select>
            </div>
            <div class="field">
                <label>Product Category</label>
                <input type="text" name="product_category" value="<?= h($inquiry['product_category'] ?? '') ?>" list="categoryList">
                <datalist id="categoryList">
                    <?php
                    $catRes = $mysqli->query("SELECT DISTINCT category FROM items WHERE category IS NOT NULL AND category <> '' ORDER BY category");
                    while ($catRow = $catRes->fetch_assoc()): ?><option value="<?= h($catRow['category']) ?>"><?php endwhile; ?>
                </datalist>
            </div>
            <div class="field">
                <label>Department</label>
                <input type="text" name="department" value="<?= h($inquiry['department']) ?>">
            </div>
            <?php if ($isAdmin): ?>
            <div class="field">
                <label>Reference No.</label>
                <input type="text" name="tender_reference_no" value="<?= h($inquiry['tender_reference_no']) ?>">
            </div>
            <?php endif; ?>
            <div class="field">
                <label>Closing Date</label>
                <input type="datetime-local" name="closing_date" value="<?= h($inquiry['closing_date'] ? date('Y-m-d\TH:i', strtotime($inquiry['closing_date'])) : '') ?>">
            </div>
            <div class="field">
                <label>Currency</label>
                <select name="currency">
                    <?php foreach (['USD', 'EUR', 'PKR', 'GBP', 'AED', 'SAR', 'CNY'] as $cur): ?>
                        <option value="<?= $cur ?>" <?= $inquiry['currency'] === $cur ? 'selected' : '' ?>><?= $cur ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($isAdmin): ?>
            <div class="field">
                <label>Original Inquiry No.</label>
                <input type="text" name="original_inquiry_no" value="<?= h($inquiry['original_inquiry_no']) ?>">
                <span class="hint">Admin only. Staff and their emails only ever see the system-generated reference.</span>
            </div>
            <?php endif; ?>
            <div class="field field-full">
                <label>Description</label>
                <textarea name="description"><?= h($inquiry['description']) ?></textarea>
            </div>
        </div>
    </div>

    <?php if ($canSeeBuyer): ?>
    <div class="form-section">
        <h2 class="form-section-title">Buyer Contact Details</h2>
        <div class="form-grid">
            <div class="field">
                <label>Contact Person</label>
                <input type="text" name="buyer_contact_person" value="<?= h($inquiry['buyer_contact_person'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Email</label>
                <input type="email" name="buyer_email" value="<?= h($inquiry['buyer_email'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Phone</label>
                <input type="text" name="buyer_phone" value="<?= h($inquiry['buyer_phone'] ?? '') ?>">
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="form-section">
        <h2 class="form-section-title">Attachment</h2>
        <div class="field">
            <label>Inquiry Document Attachment</label>
            <?= attachment_picker('attachment', INQUIRY_ATTACHMENT_ACCEPT, attachment_files($mysqli, 'attachment', $id)) ?>
            <small class="text-muted">Word, Excel, JPG or PDF only. Up to 5 files.</small>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Save Changes</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $id ?>">Cancel</a>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
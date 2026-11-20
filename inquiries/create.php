<?php
$pageTitle = 'New Inquiry';
require_once __DIR__ . '/../includes/header.php';
require_can('inquiry_create');

$errors = [];

$customers = $mysqli->query("SELECT id, name, country, department, contact_person, email, phone FROM customers ORDER BY name");
$itemsMaster = $mysqli->query("SELECT id, name, specification, unit FROM items ORDER BY name");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $original_inquiry_no  = can('inquiry_view_all') ? trim($_POST['original_inquiry_no'] ?? '') : '';
    $inquiry_type         = trim($_POST['inquiry_type'] ?? '') !== '' ? trim($_POST['inquiry_type']) : null;
    $product_category     = trim($_POST['product_category'] ?? '');
    // Receiving date and buyer contact details are admin-only. When the person
    // filling this form is not allowed to see them, anything posted under
    // those names is discarded rather than stored.
    $canSeeReceived = can('inquiry_receiving_date');
    $canSeeBuyer    = can('inquiry_buyer_details');
    $receiving_date        = $canSeeReceived ? ($_POST['receiving_date'] ?? '') : date('Y-m-d');
    $inquiry_title          = trim($_POST['inquiry_title'] ?? '');
    $description             = trim($_POST['description'] ?? '');
    $department              = trim($_POST['department'] ?? '');
    $tender_reference_no     = trim($_POST['tender_reference_no'] ?? '');
    $customer_id             = (int)($_POST['customer_id'] ?? 0);
    $buyer_contact_person    = $canSeeBuyer ? trim($_POST['buyer_contact_person'] ?? '') : '';
    $buyer_email             = $canSeeBuyer ? trim($_POST['buyer_email'] ?? '') : '';
    $buyer_phone             = $canSeeBuyer ? trim($_POST['buyer_phone'] ?? '') : '';
    $closing_date            = $_POST['closing_date'] ?? '';
    $currency                = trim($_POST['currency'] ?? 'USD');

    if ($tender_reference_no === '') $errors[] = 'Reference No. is required.';
    if ($inquiry_title === '') $errors[] = 'Inquiry title is required.';
    if (!$receiving_date) $errors[] = 'Receiving date is required.';
    if (!$customer_id) $errors[] = 'Please select a customer.';
    if ($buyer_email !== '' && !filter_var($buyer_email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Buyer email is not valid.';

    // The original number is admin-only; the reference staff see is always generated.
    if ($original_inquiry_no !== '') {
        $refCheck = $mysqli->prepare("SELECT id FROM inquiries WHERE original_inquiry_no = ?");
        $refCheck->bind_param('s', $original_inquiry_no);
        $refCheck->execute();
        if ($refCheck->get_result()->num_rows > 0) {
            $errors[] = 'That original inquiry number is already used by another inquiry.';
        }
    }

    $attachmentPath = null;
    $uploaded = attachments_upload(posted_files('attachment'), 'attachments', INQUIRY_ATTACHMENT_EXTS);
    $errors = array_merge($errors, $uploaded['errors']);

    // Parse line items from the dynamic form
    $items = [];
    $in_names = $_POST['item_name'] ?? [];
    $in_spec  = $_POST['item_spec'] ?? [];
    $in_qty   = $_POST['item_qty'] ?? [];
    $in_unit  = $_POST['item_unit'] ?? [];
    $in_make  = $_POST['item_make'] ?? [];
    $in_origin = $_POST['item_origin'] ?? [];
    foreach ($in_names as $idx => $name) {
        $name = trim((string)$name);
        if ($name === '') continue;
        $items[] = [
            'name'   => $name,
            'spec'   => trim((string)($in_spec[$idx] ?? '')),
            'qty'    => (float)($in_qty[$idx] ?? 1),
            'unit'   => trim((string)($in_unit[$idx] ?? '')),
            'make'   => trim((string)($in_make[$idx] ?? '')),
            'origin' => trim((string)($in_origin[$idx] ?? '')),
        ];
    }
    if (!empty($_POST['item_master_id']) && (int)$_POST['item_master_id'] > 0) {
        $master = $_POST['item_master_id'];
        $masterName = trim($_POST['master_name'] ?? '');
        if (!in_array($master, array_column($items, 'name'), true) && $masterName !== '') {
            $items[] = [
                'name'   => $masterName,
                'spec'   => trim($_POST['master_spec'] ?? ''),
                'qty'    => (float)($_POST['master_qty'] ?? 1),
                'unit'   => trim($_POST['master_unit'] ?? ''),
                'make'   => trim($_POST['master_make'] ?? ''),
                'origin' => trim($_POST['master_origin'] ?? ''),
            ];
        }
    }

    if (empty($errors)) {
        $newId = create_inquiry_record($mysqli, [
            'original_inquiry_no'  => $original_inquiry_no,
            'inquiry_type'         => $inquiry_type,
            'product_category'     => $product_category,
            'receiving_date'       => $receiving_date,
            'inquiry_title'        => $inquiry_title,
            'description'          => $description,
            'department'           => $department,
            'tender_reference_no'  => $tender_reference_no,
            'customer_id'          => $customer_id,
            'buyer_contact_person' => $buyer_contact_person,
            'buyer_email'          => $buyer_email,
            'buyer_phone'          => $buyer_phone,
            'attachment_path'      => $attachmentPath,
            'closing_date'         => $closing_date !== '' ? date('Y-m-d H:i:s', strtotime($closing_date)) : null,
            'currency'             => $currency,
        ], $items, (int)$_SESSION['user_id']);
        attachments_link($mysqli, 'attachment', $newId, $uploaded['files'], (int)$_SESSION['user_id']);

        flash_set("Inquiry $tender_reference_no created successfully.");
        header('Location: ' . APP_URL . '/inquiries/list.php');
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">New Inquiry</h1>
        <p class="page-subtitle">Register a new inquiry received from a customer.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/inquiries/list.php" class="btn btn-outline btn-sm">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg> Back to List
        </a>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <div class="form-section">
        <h2 class="form-section-title">
            Inquiry Details
        </h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Inquiry Title / Name <span class="req">*</span></label>
                <input type="text" name="inquiry_title" value="<?= h($_POST['inquiry_title'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Customer <span class="req">*</span></label>
                <select name="customer_id" required>
                    <option value="">-- Select Customer --</option>
                    <?php while ($c = $customers->fetch_assoc()): ?>
                        <option value="<?= (int)$c['id'] ?>"
                                data-contact-person="<?= h($c['contact_person']) ?>"
                                data-email="<?= h($c['email']) ?>"
                                data-phone="<?= h($c['phone']) ?>"
                                data-department="<?= h($c['department']) ?>"
                                <?= ((int)($_POST['customer_id'] ?? 0) === (int)$c['id']) ? 'selected' : '' ?>>
                            <?= h($c['name']) ?><?= $c['country'] ? ' — ' . h($c['country']) : '' ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <?php if (can('inquiry_receiving_date')): ?>
            <div class="field">
                <label>Receiving Date <span class="req">*</span></label>
                <input type="date" name="receiving_date" value="<?= h($_POST['receiving_date'] ?? date('Y-m-d')) ?>" required>
            </div>
            <?php endif; ?>
            <div class="field">
                <label>Inquiry Type</label>
                <select name="inquiry_type">
                    <option value="">-- Select --</option>
                    <option value="C&F" <?= ($_POST['inquiry_type'] ?? '') === 'C&F' ? 'selected' : '' ?>>C&amp;F</option>
                    <option value="FOR" <?= ($_POST['inquiry_type'] ?? '') === 'FOR' ? 'selected' : '' ?>>FOR</option>
                </select>
            </div>
            <div class="field">
                <label>Product Category</label>
                <input type="text" name="product_category" value="<?= h($_POST['product_category'] ?? '') ?>" list="categoryList" placeholder="e.g. Medical Equipment">
                <datalist id="categoryList">
                    <?php
                    $catRes = $mysqli->query("SELECT DISTINCT category FROM items WHERE category IS NOT NULL AND category <> '' ORDER BY category");
                    while ($catRow = $catRes->fetch_assoc()): ?><option value="<?= h($catRow['category']) ?>"><?php endwhile; ?>
                </datalist>
            </div>
            <div class="field">
                <label>Department</label>
                <input type="text" name="department" value="<?= h($_POST['department'] ?? '') ?>" placeholder="e.g. Procurement / Stores">
            </div>
            <div class="field">
                <label>Reference No. <span class="req">*</span></label>
                <input type="text" name="tender_reference_no" value="<?= h($_POST['tender_reference_no'] ?? '') ?>" required>
            </div>
            <div class="field">
                <label>Closing Date</label>
                <input type="datetime-local" name="closing_date" value="<?= h($_POST['closing_date'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Currency</label>
                <select name="currency">
                    <?php foreach (['USD', 'EUR', 'PKR', 'GBP', 'AED', 'SAR', 'CNY'] as $cur): ?>
                        <option value="<?= $cur ?>" <?= ($_POST['currency'] ?? 'USD') === $cur ? 'selected' : '' ?>><?= $cur ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (can('inquiry_view_all')): ?>
            <div class="field">
                <label>Original Inquiry No.</label>
                <input type="text" name="original_inquiry_no" value="<?= h($_POST['original_inquiry_no'] ?? '') ?>" placeholder="Optional">
                <span class="hint">Admin only. Staff and their emails only ever see the system-generated reference.</span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (can('inquiry_buyer_details')): ?>
    <div class="form-section">
        <h2 class="form-section-title">Buyer Contact Details</h2>
        <div class="form-grid">
            <div class="field">
                <label>Contact Person</label>
                <input type="text" name="buyer_contact_person" value="<?= h($_POST['buyer_contact_person'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Email</label>
                <input type="email" name="buyer_email" value="<?= h($_POST['buyer_email'] ?? '') ?>">
            </div>
            <div class="field">
                <label>Phone</label>
                <input type="text" name="buyer_phone" value="<?= h($_POST['buyer_phone'] ?? '') ?>">
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="form-section">
        <h2 class="form-section-title">Description</h2>
        <div class="form-grid">
            <div class="field field-full">
                <label>Description</label>
                <textarea name="description"><?= h($_POST['description'] ?? '') ?></textarea>
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">Items / Specifications</h2>
        <div class="field">
            <label>Add from item master (optional)</label>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <select id="masterItemSelect" style="flex:1; min-width:200px;" onchange="fillMasterItem()">
                    <option value="">-- Select item --</option>
                    <?php while ($im = $itemsMaster->fetch_assoc()): ?>
                        <option value="<?= (int)$im['id'] ?>" data-name="<?= h($im['name']) ?>" data-spec="<?= h($im['specification'] ?? '') ?>" data-unit="<?= h($im['unit'] ?? '') ?>">
                            <?= h($im['name']) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                <button type="button" class="btn btn-outline btn-sm" onclick="addFromMaster()">+ Add</button>
            </div>
        </div>
        <div class="table-container">
            <table class="table" id="itemsTable">
                <thead>
                    <tr>
                        <th>Item Name</th>
                        <th>Specification</th>
                        <th style="width:90px">Qty</th>
                        <th>Unit</th>
                        <th>Required Make</th>
                        <th>Required Origin</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="itemsBody">
                    <?php
                    $postedItems = $_POST['item_name'] ?? [];
                    $rowCount = max(count($postedItems), 1);
                    for ($i = 0; $i < $rowCount; $i++):
                    ?>
                    <tr class="item-row">
                        <td><input type="text" name="item_name[]" value="<?= h($_POST['item_name'][$i] ?? '') ?>" placeholder="Item name"></td>
                        <td><input type="text" name="item_spec[]" value="<?= h($_POST['item_spec'][$i] ?? '') ?>" placeholder="Spec / model"></td>
                        <td><input type="number" step="0.001" min="0" name="item_qty[]" value="<?= h($_POST['item_qty'][$i] ?? 1 ?? 1) ?>"></td>
                        <td><input type="text" name="item_unit[]" value="<?= h($_POST['item_unit'][$i] ?? '') ?>" placeholder="e.g. Unit"></td>
                        <td><input type="text" name="item_make[]" value="<?= h($_POST['item_make'][$i] ?? '') ?>" placeholder="Brand"></td>
                        <td><input type="text" name="item_origin[]" value="<?= h($_POST['item_origin'][$i] ?? '') ?>" placeholder="Country"></td>
                        <td class="text-right"><button type="button" class="btn btn-outline btn-sm" onclick="this.closest('tr').remove()">Remove</button></td>
                    </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        </div>
        <button type="button" class="btn btn-outline btn-sm" onclick="addItemRow()">+ Add Item Row</button>
    </div>

    <div class="form-section">
        <h2 class="form-section-title">Attachment</h2>
        <div class="field">
            <label>Inquiry Document Attachment</label>
            <?= attachment_picker('attachment', INQUIRY_ATTACHMENT_ACCEPT) ?>
            <small class="text-muted">Word, Excel, JPG or PDF only. Up to 5 files.</small>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn" type="submit">Create Inquiry</button>
        <a class="btn btn-outline" href="<?= APP_URL ?>/inquiries/list.php">Cancel</a>
    </div>
</form>

<script>
// When a customer is selected, pull its saved contact details into the form.
function fillCustomerDetails(force) {
    const sel = document.querySelector('select[name="customer_id"]');
    if (!sel) return;
    const opt = sel.selectedOptions[0];
    if (!opt || !opt.value) return;

    const values = {
        buyer_contact_person: opt.dataset.contactPerson || '',
        buyer_email:          opt.dataset.email || '',
        buyer_phone:          opt.dataset.phone || '',
        department:           opt.dataset.department || ''
    };
    for (const name in values) {
        const input = document.querySelector('[name="' + name + '"]');
        if (!input) continue;
        if (force || input.value.trim() === '') input.value = values[name];
    }
}

const customerSelect = document.querySelector('select[name="customer_id"]');
if (customerSelect) {
    customerSelect.addEventListener('change', function () {
        fillCustomerDetails(true);
    });
}
// On a re-rendered form, fill only the fields that are still empty so any
// details the admin typed are never overwritten.
fillCustomerDetails(false);

function addItemRow() {
    const tbody = document.getElementById('itemsBody');
    const tr = document.createElement('tr');
    tr.className = 'item-row';
    tr.innerHTML = [
        '<td><input type="text" name="item_name[]" placeholder="Item name"></td>',
        '<td><input type="text" name="item_spec[]" placeholder="Spec / model"></td>',
        '<td><input type="number" step="0.001" min="0" name="item_qty[]" value="1"></td>',
        '<td><input type="text" name="item_unit[]" placeholder="e.g. Unit"></td>',
        '<td><input type="text" name="item_make[]" placeholder="Brand"></td>',
        '<td><input type="text" name="item_origin[]" placeholder="Country"></td>',
        '<td class="text-right"><button type="button" class="btn btn-outline btn-sm" onclick="this.closest(\'tr\').remove()">Remove</button></td>'
    ].join('');
    tbody.appendChild(tr);
}

function fillMasterItem() {
    const sel = document.getElementById('masterItemSelect');
    window._master = null;
    const opt = sel.selectedOptions[0];
    if (opt) {
        window._master = {
            name: opt.dataset.name,
            spec: opt.dataset.spec,
            unit: opt.dataset.unit
        };
    }
}

function addFromMaster() {
    if (!window._master || !window._master.name) { alert('Select an item from the master list first.'); return; }
    const name = window._master.name;
    const tbody = document.getElementById('itemsBody');
    for (const input of tbody.querySelectorAll('input[name="item_name[]"]')) {
        if (input.value.trim() === name) { alert('Item already added.'); return; }
    }
    const tr = document.createElement('tr');
    tr.className = 'item-row';
    tr.innerHTML = [
        '<td><input type="text" name="item_name[]" value="' + name.replace(/"/g, '&quot;') + '"></td>',
        '<td><input type="text" name="item_spec[]" value="' + (window._master.spec || '').replace(/"/g, '&quot;') + '"></td>',
        '<td><input type="number" step="0.001" min="0" name="item_qty[]" value="1"></td>',
        '<td><input type="text" name="item_unit[]" value="' + (window._master.unit || '').replace(/"/g, '&quot;') + '"></td>',
        '<td><input type="text" name="item_make[]" placeholder="Brand"></td>',
        '<td><input type="text" name="item_origin[]" placeholder="Country"></td>',
        '<td class="text-right"><button type="button" class="btn btn-outline btn-sm" onclick="this.closest(\'tr\').remove()">Remove</button></td>'
    ].join('');
    tbody.appendChild(tr);
}

</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
<?php
$pageTitle = 'Assign Inquiry';
require_once __DIR__ . '/../includes/header.php';
require_can('inquiry_assign');
// Handing an inquiry to another user (including a re-assignment) is an
// admin-only action: staff may work an inquiry that is theirs, but they may
// never pass it on to a colleague.
require_can('inquiry_sub_assign');

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $mysqli->prepare("SELECT * FROM inquiries WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$inquiry = $stmt->get_result()->fetch_assoc();
if (!$inquiry) { not_found('Inquiry'); }

// Get currently assigned users
$currentAssignees = [];
$ca = $mysqli->prepare("SELECT user_id FROM inquiry_assignments WHERE inquiry_id = ?");
$ca->bind_param('i', $id);
$ca->execute();
$r = $ca->get_result();
while ($row = $r->fetch_assoc()) {
    $currentAssignees[] = (int)$row['user_id'];
}
if (empty($currentAssignees) && !empty($inquiry['assigned_to'])) {
    $currentAssignees[] = (int)$inquiry['assigned_to'];
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $assignedToList = $_POST['assigned_to'] ?? [];
    if (!is_array($assignedToList)) {
        $assignedToList = $assignedToList !== '' ? [(int)$assignedToList] : [];
    }
    $assignedToList = array_values(array_filter(array_map('intval', $assignedToList), function($v){ return $v > 0; }));
    $assignedToList = array_values(array_unique($assignedToList));
    $assignmentClosingDate = $_POST['assignment_closing_date'] ?? '';

    if (empty($assignedToList)) $errors[] = 'Please select at least one employee.';
    if (trim($assignmentClosingDate) === '') $errors[] = 'Assignment closing date is required.';
    // Validate all users
    $validUsers = [];
    if (!empty($assignedToList)) {
        $in = implode(',', array_fill(0, count($assignedToList), '?'));
        $types = str_repeat('i', count($assignedToList));
        $ustmt = $mysqli->prepare("SELECT id, name, role, is_active FROM users WHERE id IN ($in)");
        $ustmt->bind_param($types, ...$assignedToList);
        $ustmt->execute();
        $ures = $ustmt->get_result();
        while ($u = $ures->fetch_assoc()) {
            if ((int)$u['is_active'] !== 1) {
                $errors[] = h($u['name']) . ' is deactivated and cannot be assigned an inquiry.';
                continue;
            }
            $validUsers[(int)$u['id']] = $u;
        }
        // Check if all requested users are valid
        foreach ($assignedToList as $aid) {
            if (!isset($validUsers[$aid])) {
                // might be missing or deactivated already added to errors
            }
        }
    }

    if (empty($errors) && !empty($validUsers)) {
        $assignmentClosingDateSql = $assignmentClosingDate !== '' ? date('Y-m-d H:i:s', strtotime($assignmentClosingDate)) : null;
        // Keep primary assignment for backward compatibility (first assigned user)
        $primary = array_key_first($validUsers);
        if ($primary === null && !empty($assignedToList)) $primary = $assignedToList[0];
        $stmt = $mysqli->prepare("UPDATE inquiries SET assigned_to=?, assigned_date=NOW(), assignment_closing_date=? WHERE id=?");
        $stmt->bind_param('isi', $primary, $assignmentClosingDateSql, $id);
        $stmt->execute();

        // Sync assignments
        $mysqli->query("DELETE FROM inquiry_assignments WHERE inquiry_id = " . (int)$id);
        $ins = $mysqli->prepare("INSERT IGNORE INTO inquiry_assignments (inquiry_id, user_id, assigned_by) VALUES (?, ?, ?)");
        $adminId = $_SESSION['user_id'] ?? null;
        foreach ($validUsers as $uid => $uinfo) {
            $ins->bind_param('iii', $id, $uid, $adminId);
            $ins->execute();
            notify_user($mysqli, $uid, $id, 'assignment', [
                'user_name' => $uinfo['name'],
                'system_ref_no' => $inquiry['system_ref_no'],
                'inquiry_title' => $inquiry['inquiry_title'],
                'closing_date' => $assignmentClosingDateSql ? date('d M Y H:i', strtotime($assignmentClosingDateSql)) : ($inquiry['closing_date'] ? date('d M Y H:i', strtotime($inquiry['closing_date'])) : 'not set'),
            ]);
        }

        // Workflow stage 2: assigning moves the inquiry to "Assigned".
        if ($inquiry['status'] === 'Inquiry Received') {
            set_inquiry_status($mysqli, $id, 'Assigned', $_SESSION['user_id']);
        } elseif ($inquiry['status'] === 'Pending Clarification') {
            set_inquiry_status($mysqli, $id, 'Assigned', $_SESSION['user_id']);
        }

        flash_set('Inquiry assigned successfully. Notifications sent to assigned users.');
        header('Location: ' . APP_URL . '/inquiries/view.php?id=' . $id);
        exit;
    } elseif (empty($errors) && empty($validUsers)) {
        $errors[] = 'Please select at least one valid employee.';
    }
}

$users = $mysqli->query("SELECT id, name, role FROM users WHERE is_active = 1 ORDER BY name");
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/assign-dropdown.css">
<div class="page-header">
    <div>
        <h1 class="page-title">Assign Inquiry: <?= h(inquiry_ref($inquiry)) ?></h1>
        <p class="page-subtitle">Set the responsible employee(s) and their assignment closing date.</p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/inquiries/view.php?id=<?= $id ?>" class="btn btn-outline btn-sm">Back to Inquiry</a>
    </div>
</div>

<div class="card" style="overflow: visible; position: relative; z-index: 50;">
    <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">

        <div class="form-grid" style="grid-template-columns: 1.7fr 1fr !important; gap: 16px; align-items: end;">
            <div class="field">
                <label>Assign to (multiple allowed) *</label>
                <div class="assign-dd" id="assignDropdown">
                    <button type="button" class="assign-dd-toggle" id="assignToggle">
                        <span class="text placeholder" id="assignToggleText">Select users</span>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
                    </button>
                    <div class="assign-dd-menu">
                        <div class="assign-dd-search">
                            <input type="text" id="assignSearch" placeholder="Search users by name or role..." autocomplete="off">
                        </div>
                        <div class="assign-dd-list" id="assignList">
                            <?php $users->data_seek(0); while ($s = $users->fetch_assoc()): 
                                $sid = (int)$s['id'];
                                $checked = in_array($sid, $currentAssignees, true) ? 'checked' : '';
                                $role = role_label($s['role']);
                            ?>
                            <label class="assign-dd-item" data-assign-item data-name="<?= h(strtolower($s['name'])) ?>" data-role="<?= h(strtolower($role)) ?>">
                                <input type="checkbox" name="assigned_to[]" value="<?= $sid ?>" <?= $checked ?>>
                                <div class="info">
                                    <span class="name"><?= h($s['name']) ?></span>
                                    <span class="role"><?= h($role) ?></span>
                                </div>
                            </label>
                            <?php endwhile; ?>
                        </div>
                        <div class="assign-dd-footer">
                            <span><span id="assignCount">0</span> selected</span>
                            <div class="assign-dd-actions">
                                <button type="button" data-assign-action="select-all">Select all</button>
                                <button type="button" data-assign-action="clear-all">Clear</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="field">
                <label>Assignment Closing Date *</label>
                <input type="datetime-local" name="assignment_closing_date" required
                       value="<?= h(!empty($inquiry['assignment_closing_date']) ? date('Y-m-d\TH:i', strtotime($inquiry['assignment_closing_date'])) : '') ?>">
                <small class="text-muted">Admin-set due date/time for the assigned staff.</small>
            </div>
        </div>
        <script>
        (function(){
            const dd = document.getElementById('assignDropdown');
            const toggle = document.getElementById('assignToggle');
            const toggleText = document.getElementById('assignToggleText');
            const list = document.getElementById('assignList');
            const search = document.getElementById('assignSearch');
            const count = document.getElementById('assignCount');
            function updateCount(){
                let c = 0;
                const names = [];
                list.querySelectorAll('input[type=checkbox]:checked').forEach(function(cb){
                    c++;
                    const item = cb.closest('.assign-dd-item');
                    const name = item ? item.querySelector('.name')?.textContent : cb.value;
                    if(name) names.push(name);
                });
                count.textContent = c;
                if(c === 0){
                    toggleText.textContent = 'Select users';
                    toggleText.classList.add('placeholder');
                }else{
                    toggleText.textContent = names.join(', ');
                    toggleText.classList.remove('placeholder');
                }
            }
            toggle.addEventListener('click', function(e){
                e.preventDefault();
                dd.classList.toggle('open');
                if(dd.classList.contains('open')){
                    setTimeout(function(){ search.focus(); }, 50);
                }
            });
            document.addEventListener('click', function(e){
                if(!dd.contains(e.target)){
                    dd.classList.remove('open');
                }
            });
            list.addEventListener('change', updateCount);
            document.querySelector('[data-assign-action="select-all"]').addEventListener('click', function(){
                list.querySelectorAll('.assign-dd-item:not([style*="display: none"]) input[type=checkbox]').forEach(function(cb){
                    cb.checked = true;
                });
                updateCount();
            });
            document.querySelector('[data-assign-action="clear-all"]').addEventListener('click', function(){
                list.querySelectorAll('input[type=checkbox]').forEach(function(cb){
                    cb.checked = false;
                });
                updateCount();
            });
            search.addEventListener('input', function(){
                const q = this.value.toLowerCase();
                list.querySelectorAll('[data-assign-item]').forEach(function(item){
                    const name = item.getAttribute('data-name') || '';
                    const role = item.getAttribute('data-role') || '';
                    if(name.indexOf(q) !== -1 || role.indexOf(q) !== -1){
                        item.style.display = 'flex';
                    }else{
                        item.style.display = 'none';
                    }
                });
            });
            updateCount();
        })();
        </script>

        <div class="form-actions">
            <button class="btn" type="submit">Assign & Notify</button>
            <a class="btn btn-outline" href="<?= APP_URL ?>/inquiries/view.php?id=<?= $id ?>">Cancel</a>
        </div>
    </form>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
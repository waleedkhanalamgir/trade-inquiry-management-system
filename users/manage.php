<?php
$pageTitle = 'Users';
$settingActive = 'users';
require_once __DIR__ . '/../includes/settings_header.php';

$errors = [];
$editUser = null;
$formMode = null;

// Which dialog to re-open after a failed validation. Any GET param other than
// the edit id (e.g. ?new=1) opens the "Add User" dialog - that keeps the page
// usable without JavaScript, where the buttons are plain links.
$openDialog = isset($_GET['edit']) ? 'editUserModal' : (isset($_GET['new']) ? 'newUserModal' : '');

// Handle edit / toggle actions
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $editStmt = $mysqli->prepare("SELECT * FROM users WHERE id = ?");
    $editStmt->bind_param('i', $editId);
    $editStmt->execute();
    $editUser = $editStmt->get_result()->fetch_assoc();
    if (!$editUser) $openDialog = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    // Toggle active status
    if (isset($_POST['toggle_active'])) {
        $uid = (int)$_POST['toggle_active'];
        $mysqli->query("UPDATE users SET is_active = NOT is_active WHERE id = $uid");
        flash_set('User status updated.');
        header('Location: ' . APP_URL . '/users/manage.php');
        exit;
    }

    // Edit user
    if (isset($_POST['edit_user'])) {
        $formMode = 'edit';
        $uid = (int)$_POST['user_id'];
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $role = $_POST['role'] ?? 'staff';
        $designation = trim($_POST['designation'] ?? '');
        $password = $_POST['password'] ?? '';

        // Re-read the record so the dialog re-renders with the submitted values.
        $editStmt = $mysqli->prepare("SELECT * FROM users WHERE id = ?");
        $editStmt->bind_param('i', $uid);
        $editStmt->execute();
        $editUser = $editStmt->get_result()->fetch_assoc();
        if (!$editUser) {
            $editUser = ['id' => $uid, 'name' => $name, 'email' => $email, 'designation' => $designation, 'role' => $role];
        }
        $openDialog = 'editUserModal';

        if ($name === '') $errors[] = 'Name is required.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';
        if (!in_array($role, ['admin','staff'], true)) $errors[] = 'Invalid role.';
        if ($designation === '') $errors[] = 'Designation is required.';

        if (empty($errors)) {
            $check = $mysqli->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $check->bind_param('si', $email, $uid);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $errors[] = 'Another user with this email already exists.';
            } else {
                if ($password !== '') {
                    if (strlen($password) < 6) {
                        $errors[] = 'Password must be at least 6 characters.';
                    } else {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt = $mysqli->prepare("UPDATE users SET name=?, email=?, role=?, designation=?, password=? WHERE id=?");
                        $stmt->bind_param('sssssi', $name, $email, $role, $designation, $hash, $uid);
                        $stmt->execute();
                    }
                } else {
                    $stmt = $mysqli->prepare("UPDATE users SET name=?, email=?, role=?, designation=? WHERE id=?");
                    $stmt->bind_param('ssssi', $name, $email, $role, $designation, $uid);
                    $stmt->execute();
                }
                if (empty($errors)) {
                    flash_set('User updated successfully.');
                    header('Location: ' . APP_URL . '/users/manage.php');
                    exit;
                }
            }
        }
    }

    // Create new user
    if (isset($_POST['create_user'])) {
        $formMode = 'create';
        $openDialog = 'newUserModal';
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $role = $_POST['role'] ?? 'staff';
        $designation = trim($_POST['designation'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($name === '') $errors[] = 'Name is required.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';
        if (strlen($password) < 6) $errors[] = 'Password must be at least 6 characters.';
        if (!in_array($role, ['admin','staff'], true)) $errors[] = 'Invalid role.';
        if ($designation === '') $errors[] = 'Designation is required.';

        if (empty($errors)) {
            $check = $mysqli->prepare("SELECT id FROM users WHERE email = ?");
            $check->bind_param('s', $email);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $errors[] = 'A user with this email already exists.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $mysqli->prepare("INSERT INTO users (name, email, password, role, designation) VALUES (?,?,?,?,?)");
                $stmt->bind_param('sssss', $name, $email, $hash, $role, $designation);
                $stmt->execute();
                flash_set('User created successfully.');
                header('Location: ' . APP_URL . '/users/manage.php');
                exit;
            }
        }
    }
}

// Org-wide totals for the page subtitle. Kept separate from the filtered row
// set below so the counts stay stable while the user types in the search box.
$statsRow = $mysqli->query("SELECT COUNT(*) AS total,
                                   COALESCE(SUM(is_active = 1), 0) AS active_count,
                                   COALESCE(SUM(role = 'admin'), 0) AS admin_count
                            FROM users")->fetch_assoc();
$totalAccounts = (int)$statsRow['total'];
$activeCount = (int)$statsRow['active_count'];
$adminCount = (int)$statsRow['admin_count'];

$searchQuery = trim($_GET['q'] ?? '');
$usersSql = "SELECT id, name, email, role, designation, is_active, created_at FROM users WHERE 1=1";
$usersParams = [];
$usersTypes = '';
if ($searchQuery !== '') {
    $like = "%$searchQuery%";
    $usersSql .= " AND (name LIKE ? OR email LIKE ? OR designation LIKE ? OR role LIKE ?)";
    array_push($usersParams, $like, $like, $like, $like);
    $usersTypes = 'ssss';
}
$usersSql .= " ORDER BY created_at DESC";

$usersStmt = $mysqli->prepare($usersSql);
if ($usersParams) $usersStmt->bind_param($usersTypes, ...$usersParams);
$usersStmt->execute();
$userRows = $usersStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$totalUsers = count($userRows);

$empStats = [];
$pairSql = "(SELECT ia.user_id, ia.inquiry_id FROM inquiry_assignments ia
             UNION
             SELECT i2.assigned_to AS user_id, i2.id AS inquiry_id FROM inquiries i2
              WHERE i2.assigned_to IS NOT NULL AND i2.assigned_to <> 0
                AND NOT EXISTS (SELECT 1 FROM inquiry_assignments x WHERE x.inquiry_id = i2.id AND x.user_id = i2.assigned_to))";
$statRes = $mysqli->query("SELECT p.user_id,
        COUNT(i.id) AS assigned,
        COALESCE(SUM(i.status = 'Completed'), 0) AS completed,
        COALESCE(SUM(i.completion_result = 'Technically Accepted'), 0) AS tech_accepted,
        COALESCE(SUM(i.completion_result = 'Technically Rejected'), 0) AS tech_rejected
    FROM $pairSql p
    JOIN inquiries i ON i.id = p.inquiry_id
    GROUP BY p.user_id");
if ($statRes) {
    while ($sr = $statRes->fetch_assoc()) $empStats[(int)$sr['user_id']] = $sr;
}

function user_initials(string $name): string {
    $initials = '';
    foreach (preg_split('/\s+/', trim($name)) as $part) {
        if ($part !== '' && strlen($initials) < 2) {
            $initials .= strtoupper(substr($part, 0, 1));
        }
    }
    return $initials !== '' ? $initials : '?';
}
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Users</h1>
        <p class="page-subtitle"><?= $totalAccounts ?> account<?= $totalAccounts === 1 ? '' : 's' ?> &middot; <?= $activeCount ?> active &middot; <?= $adminCount ?> admin<?= $adminCount === 1 ? '' : 's' ?></p>
    </div>
    <div class="header-quick-actions">
        <a href="<?= APP_URL ?>/users/manage.php?new=1" class="btn btn-primary" data-modal-open="newUserModal">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg>
            New User
        </a>
    </div>
</div>

<div class="card" style="padding:14px 20px;">
    <form method="get" data-live-search style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
        <div style="flex:1; min-width:220px;">
            <label>Search</label>
            <input type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="Name, email, designation or role..." autocomplete="off">
        </div>
        <div>
            <button class="btn" type="submit" style="margin-top:0;">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                Search
            </button>
        </div>
    </form>
</div>

<div class="card" data-search-results style="padding:0; overflow:hidden;">
    <div class="card-header">
        <h2>Team Members</h2>
        <span class="text-muted text-sm">
            <?php if ($searchQuery !== ''): ?>
                <?= $totalUsers ?> match<?= $totalUsers === 1 ? '' : 'es' ?> for &ldquo;<?= h($searchQuery) ?>&rdquo;
            <?php else: ?>
                <?= $totalUsers ?> total
            <?php endif; ?>
        </span>
    </div>
    <div class="table-container">
        <table class="table">
            <thead>
                <tr>
                    <th>User</th>
                    <th>Designation</th>
                    <th>Role</th>
                    <th>Assigned</th>
                    <th>Completed</th>
                    <th>Tech. Accepted</th>
                    <th>Tech. Rejected</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($totalUsers === 0): ?>
                <tr>
                    <td colspan="10" class="text-center empty-state">
                        <?php if ($searchQuery !== ''): ?>
                            No users match &ldquo;<?= h($searchQuery) ?>&rdquo;.
                        <?php else: ?>
                            No users yet. Use &ldquo;New User&rdquo; to add the first one.
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endif; ?>
            <?php foreach ($userRows as $u):
                $us = $empStats[(int)$u['id']] ?? ['assigned' => 0, 'completed' => 0, 'tech_accepted' => 0, 'tech_rejected' => 0];
            ?>
                <tr>
                    <td>
                        <div class="user-cell">
                            <span class="user-avatar-sm"><?= h(user_initials($u['name'])) ?></span>
                            <div class="user-meta-cell">
                                <span class="user-name"><?= h($u['name']) ?></span>
                                <span class="user-email"><?= h($u['email']) ?></span>
                            </div>
                        </div>
                    </td>
                    <td><?= h($u['designation'] ?: '-') ?></td>
                    <td><span class="status-pill <?= $u['role'] === 'admin' ? 'status-assigned' : '' ?>"><?= h(role_label($u['role'])) ?></span></td>
                    <td><?= (int)$us['assigned'] ?></td>
                    <td><span class="status-pill status-completed"><?= (int)$us['completed'] ?></span></td>
                    <td><span class="status-pill status-completed"><?= (int)$us['tech_accepted'] ?></span></td>
                    <td><span class="status-pill status-cancelled"><?= (int)$us['tech_rejected'] ?></span></td>
                    <td>
                        <span class="status-pill <?= $u['is_active'] ? 'status-completed' : 'status-cancelled' ?>"><?= $u['is_active'] ? 'Active' : 'Inactive' ?></span>
                    </td>
                    <td class="text-nowrap text-muted"><?= h(date('d M Y', strtotime($u['created_at']))) ?></td>
                    <td class="text-right text-nowrap">
                        <a href="<?= APP_URL ?>/reports/employee.php?id=<?= (int)$u['id'] ?>" class="btn btn-outline btn-sm">Report</a>
                        <a href="<?= APP_URL ?>/users/manage.php?edit=<?= (int)$u['id'] ?>" class="btn btn-outline btn-sm"
                           data-modal-open="editUserModal"
                           data-modal-title="Edit User: <?= h($u['name']) ?>"
                           data-name="<?= h($u['name']) ?>"
                           data-email="<?= h($u['email']) ?>"
                           data-designation="<?= h($u['designation'] ?? '') ?>"
                           data-role="<?= h($u['role']) ?>"
                           data-user-id="<?= (int)$u['id'] ?>">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>Edit
                        </a>
                        <form method="post" style="display:inline;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="toggle_active" value="<?= (int)$u['id'] ?>">
                            <button type="submit" class="btn <?= $u['is_active'] ? 'btn-outline' : 'btn-primary' ?> btn-sm"><?= $u['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal<?= $openDialog === 'newUserModal' ? ' open' : '' ?>" id="newUserModal" role="dialog" aria-modal="true" aria-labelledby="newUserModalTitle" aria-hidden="true">
    <div class="modal-backdrop" data-modal-close></div>
    <div class="modal-dialog">
        <form method="post" data-modal-form>
            <?= csrf_field() ?>
            <input type="hidden" name="create_user" value="1">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title" id="newUserModalTitle">Add New User</h2>
                    <p class="modal-subtitle">Create a staff or admin login for the system.</p>
                </div>
                <button type="button" class="modal-close" data-modal-close aria-label="Close">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="modal-body">
                <div data-modal-errors>
                    <?php if ($formMode === 'create'): foreach ($errors as $e): ?>
                        <div class="alert alert-error"><?= h($e) ?></div>
                    <?php endforeach; endif; ?>
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label for="newUserName">Full Name <span class="req">*</span></label>
                        <input type="text" id="newUserName" name="name" value="<?= $formMode === 'create' ? h($_POST['name'] ?? '') : '' ?>" required>
                    </div>
                    <div class="field">
                        <label for="newUserEmail">Email <span class="req">*</span></label>
                        <input type="email" id="newUserEmail" name="email" value="<?= $formMode === 'create' ? h($_POST['email'] ?? '') : '' ?>" required>
                    </div>
                    <div class="field">
                        <label for="newUserDesignation">Designation <span class="req">*</span></label>
                        <input type="text" id="newUserDesignation" name="designation" value="<?= $formMode === 'create' ? h($_POST['designation'] ?? '') : '' ?>" placeholder="e.g. Procurement Officer" required>
                    </div>
                    <div class="field">
                        <label for="newUserRole">Role <span class="req">*</span></label>
                        <select id="newUserRole" name="role" data-modal-field="role">
                            <?php foreach (['staff', 'admin'] as $r): ?>
                                <option value="<?= $r ?>" <?= ($formMode === 'create' && ($_POST['role'] ?? 'staff') === $r) ? 'selected' : '' ?>><?= h(role_label($r)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field field-full">
                        <label for="newUserPassword">Password <span class="req">*</span></label>
                        <input type="password" id="newUserPassword" name="password" minlength="6" required>
                        <span class="hint">Minimum 6 characters.</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <a href="<?= APP_URL ?>/users/manage.php" class="btn btn-outline" data-modal-close>Cancel</a>
                <button type="submit" class="btn btn-primary">Create User</button>
            </div>
        </form>
    </div>
</div>

<div class="modal<?= $openDialog === 'editUserModal' ? ' open' : '' ?>" id="editUserModal" role="dialog" aria-modal="true" aria-labelledby="editUserModalTitle" aria-hidden="true">
    <div class="modal-backdrop" data-modal-close></div>
    <div class="modal-dialog">
        <form method="post" data-modal-form>
            <?= csrf_field() ?>
            <input type="hidden" name="edit_user" value="1">
            <input type="hidden" name="user_id" value="<?= (int)($editUser['id'] ?? 0) ?>" data-modal-field="user-id">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title" id="editUserModalTitle" data-modal-title-text><?= $editUser ? 'Edit User: ' . h($editUser['name']) : 'Edit User' ?></h2>
                    <p class="modal-subtitle">Update details, role or reset the password.</p>
                </div>
                <button type="button" class="modal-close" data-modal-close aria-label="Close">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="modal-body">
                <div data-modal-errors>
                    <?php if ($formMode === 'edit'): foreach ($errors as $e): ?>
                        <div class="alert alert-error"><?= h($e) ?></div>
                    <?php endforeach; endif; ?>
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label for="editUserName">Full Name <span class="req">*</span></label>
                        <input type="text" id="editUserName" name="name" data-modal-field="name" value="<?= h($editUser['name'] ?? '') ?>" required>
                    </div>
                    <div class="field">
                        <label for="editUserEmail">Email <span class="req">*</span></label>
                        <input type="email" id="editUserEmail" name="email" data-modal-field="email" value="<?= h($editUser['email'] ?? '') ?>" required>
                    </div>
                    <div class="field">
                        <label for="editUserDesignation">Designation <span class="req">*</span></label>
                        <input type="text" id="editUserDesignation" name="designation" data-modal-field="designation" value="<?= h($editUser['designation'] ?? '') ?>" required>
                    </div>
                    <div class="field">
                        <label for="editUserRole">Role <span class="req">*</span></label>
                        <select id="editUserRole" name="role" data-modal-field="role">
                            <?php foreach (['staff', 'admin'] as $r): ?>
                                <option value="<?= $r ?>" <?= ($editUser['role'] ?? 'staff') === $r ? 'selected' : '' ?>><?= h(role_label($r)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field field-full">
                        <label for="editUserPassword">New Password</label>
                        <input type="password" id="editUserPassword" name="password" minlength="6" data-modal-field="password" autocomplete="new-password">
                        <span class="hint">Leave blank to keep the current password. Minimum 6 characters.</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <a href="<?= APP_URL ?>/users/manage.php" class="btn btn-outline" data-modal-close>Cancel</a>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/settings_footer.php'; ?>

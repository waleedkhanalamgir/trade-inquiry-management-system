<?php
$pageTitle = 'My Account';
require_once __DIR__ . '/includes/header.php';

$me = current_user();
$errors = [];

$stmt = $mysqli->prepare("SELECT id, name, email, role, designation, password FROM users WHERE id = ?");
$stmt->bind_param('i', $me['id']);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
if (!$user) {
    logout_user();
    header('Location: ' . APP_URL . '/login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    verify_csrf();

    $name  = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');

    $user['name']  = $name;
    $user['email'] = $email;

    if ($name === '') $errors[] = 'Name is required.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';

    if (empty($errors)) {
        $check = $mysqli->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $check->bind_param('si', $email, $me['id']);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            $errors[] = 'Another user with this email already exists.';
        } else {
            $upd = $mysqli->prepare("UPDATE users SET name = ?, email = ? WHERE id = ?");
            $upd->bind_param('ssi', $name, $email, $me['id']);
            $upd->execute();

            $_SESSION['user_name']  = $name;
            $_SESSION['user_email'] = $email;

            flash_set('Your details have been updated.');
            header('Location: ' . APP_URL . '/account.php');
            exit;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    verify_csrf();

    $current  = $_POST['current_password'] ?? '';
    $new      = $_POST['new_password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    if ($current === '') {
        $errors[] = 'Enter your current password.';
    } elseif (!password_verify($current, $user['password'])) {
        $errors[] = 'Your current password is incorrect.';
    }

    if (strlen($new) < 6) {
        $errors[] = 'The new password must be at least 6 characters.';
    }
    if ($new !== $confirm) {
        $errors[] = 'The new password and confirmation do not match.';
    }
    if ($new !== '' && $current !== '' && $new === $current) {
        $errors[] = 'The new password must be different from your current password.';
    }

    if (empty($errors)) {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $upd = $mysqli->prepare("UPDATE users SET password = ? WHERE id = ?");
        $upd->bind_param('si', $hash, $me['id']);
        $upd->execute();
        flash_set('Your password has been changed.');
        header('Location: ' . APP_URL . '/account.php');
        exit;
    }
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">My Account</h1>
        <p class="page-subtitle">Edit your name, email and password.</p>
    </div>
</div>

<?php if ($errors): ?>
<div class="alert alert-error">
    <?php foreach ($errors as $error): ?>
        <div><?= h($error) ?></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card" style="max-width:640px;">
    <h2 style="margin-top:0; font-size:1.05rem;">Account Details</h2>
    <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="update_profile" value="1">

        <label for="name">Name *</label>
        <input type="text" id="name" name="name" value="<?= h($user['name']) ?>" required autocomplete="name">

        <label for="email">Email *</label>
        <input type="email" id="email" name="email" value="<?= h($user['email']) ?>" required autocomplete="email">

        <button class="btn btn-primary" type="submit" style="margin-top:14px;">Save Details</button>
    </form>
</div>

<div class="card" style="max-width:640px; margin-top:14px;">
    <h2 style="margin-top:0; font-size:1.05rem;">Change Password</h2>
    <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="change_password" value="1">

        <label for="current_password">Current Password *</label>
        <input type="password" id="current_password" name="current_password" required autocomplete="current-password">

        <label for="new_password">New Password *</label>
        <input type="password" id="new_password" name="new_password" minlength="6" required autocomplete="new-password">
        <span class="hint" style="display:block; margin-top:4px;">Minimum 6 characters.</span>

        <label for="confirm_password">Confirm New Password *</label>
        <input type="password" id="confirm_password" name="confirm_password" minlength="6" required autocomplete="new-password">

        <button class="btn btn-primary" type="submit" style="margin-top:14px;">Update Password</button>
    </form>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

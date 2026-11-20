<?php
$pageTitle = 'Notifications';
require_once __DIR__ . '/includes/header.php';

$me = current_user();

// Mark all as read when viewing
$mysqli->query("UPDATE notifications SET is_read = 1 WHERE user_id = {$me['id']}");

$stmt = $mysqli->prepare("SELECT n.*, COALESCE(NULLIF(i.tender_reference_no, ''), i.system_ref_no) AS system_ref_no FROM notifications n
                           LEFT JOIN inquiries i ON i.id = n.inquiry_id
                           WHERE n.user_id = ? ORDER BY n.created_at DESC LIMIT 50");
$stmt->bind_param('i', $me['id']);
$stmt->execute();
$rows = $stmt->get_result();
?>
<h1>Notifications</h1>
<div class="card">
    <table>
        <tr><th>Date</th><th>Type</th><th>Inquiry</th><th>Message</th></tr>
        <?php if ($rows->num_rows === 0): ?>
            <tr><td colspan="4">No notifications yet.</td></tr>
        <?php endif; ?>
        <?php while ($n = $rows->fetch_assoc()): ?>
            <tr>
                <td><?= h(date('d M Y H:i', strtotime($n['created_at']))) ?></td>
                <td><?= h($n['type']) ?></td>
                <td><?= $n['inquiry_id'] ? '<a href="' . APP_URL . '/inquiries/view.php?id=' . $n['inquiry_id'] . '">' . h($n['system_ref_no']) . '</a>' : '-' ?></td>
                <td><?= h($n['message']) ?></td>
            </tr>
        <?php endwhile; ?>
    </table>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

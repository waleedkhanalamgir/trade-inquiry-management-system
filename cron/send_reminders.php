<?php
/**
 * Deadline reminder engine.
 *
 * Sends reminders before an inquiry's closing date to the
 * responsible employee. Each reminder is sent once per inquiry
 * (tracked via the reminder_*_sent flags), so re-running this
 * script is always safe.
 *
 * Schedule to run every 30-60 minutes, e.g.:
 *   *\/30 * * * * php /path/to/ims/cron/send_reminders.php >> /path/to/logs/reminders.log 2>&1
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$now = new DateTime();

$terminal = "'Completed','Cancelled'";
$sql = "SELECT i.*, u.name AS staff_name, u.id AS staff_id
        FROM inquiries i
        JOIN users u ON u.id = i.assigned_to
        WHERE i.status NOT IN ($terminal)
          AND i.closing_date IS NOT NULL";
$result = $mysqli->query($sql);

$sent = 0;
while ($row = $result->fetch_assoc()) {
    $deadline = new DateTime($row['closing_date']);
    $hoursLeft = ($deadline->getTimestamp() - $now->getTimestamp()) / 3600;

    // 48-hour critical reminder
    if (!$row['reminder_48h_sent'] && $hoursLeft <= 48 && $hoursLeft > 0) {
        notify_user($mysqli, $row['staff_id'], $row['id'], 'reminder_48h', [
            'system_ref_no' => $row['system_ref_no'],
            'staff_name' => $row['staff_name'],
            'closing_date' => $deadline->format('d M Y H:i'),
        ]);
        $mysqli->query("UPDATE inquiries SET reminder_48h_sent = 1 WHERE id = {$row['id']}");
        $sent++;
    }
    // 2-day reminder window: between 48h and 72h remaining
    if (!$row['reminder_2d_sent'] && $hoursLeft <= 72 && $hoursLeft > 48) {
        notify_user($mysqli, $row['staff_id'], $row['id'], 'reminder_2d', [
            'system_ref_no' => $row['system_ref_no'],
            'staff_name' => $row['staff_name'],
            'closing_date' => $deadline->format('d M Y H:i'),
        ]);
        $mysqli->query("UPDATE inquiries SET reminder_2d_sent = 1 WHERE id = {$row['id']}");
        $sent++;
    }
    // 3-day reminder window: between 72h and 96h remaining
    if (!$row['reminder_3d_sent'] && $hoursLeft <= 96 && $hoursLeft > 72) {
        notify_user($mysqli, $row['staff_id'], $row['id'], 'reminder_3d', [
            'system_ref_no' => $row['system_ref_no'],
            'staff_name' => $row['staff_name'],
            'closing_date' => $deadline->format('d M Y H:i'),
        ]);
        $mysqli->query("UPDATE inquiries SET reminder_3d_sent = 1 WHERE id = {$row['id']}");
        $sent++;
    }
}

echo "[" . $now->format('Y-m-d H:i:s') . "] Reminder run complete. Notifications sent: $sent\n";
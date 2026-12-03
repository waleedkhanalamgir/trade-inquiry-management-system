<?php
/**
 * Daily overdue alerts for staff.
 *
 * Once a day, staff with open inquiries past their closing date get a bell
 * notification (and desktop pop-up) for each overdue inquiry, plus one summary
 * email. Admins are not included: they receive only the two specific emails.
 *
 * Safe to run more than once a day: overdue_alert_log remembers who was
 * already alerted today.
 *
 * Schedule once a day, e.g. every morning at 9:00:
 *   0 9 * * * php /var/www/vhosts/cat.com.pk/httpdocs/ims/cron/overdue_alerts.php >> /var/www/vhosts/cat.com.pk/logs/overdue.log 2>&1
 */
if (PHP_SAPI !== 'cli' && !isset($_GET['run'])) {
    http_response_code(403);
    exit('Run from cron (command line).');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mailer.php';

$today = date('Y-m-d');

$mysqli->query("CREATE TABLE IF NOT EXISTS overdue_alert_log (
    user_id INT NOT NULL,
    sent_on DATE NOT NULL,
    PRIMARY KEY (user_id, sent_on)
)");

$sql = "SELECT i.id, i.closing_date, i.inquiry_title, i.tender_reference_no, i.system_ref_no,
               GROUP_CONCAT(DISTINCT au.id) AS user_ids
          FROM inquiries i
          LEFT JOIN inquiry_assignments ia ON ia.inquiry_id = i.id
          LEFT JOIN users au ON au.is_active = 1 AND au.role <> 'admin'
                            AND (au.id = ia.user_id OR au.id = i.assigned_to)
         WHERE i.status NOT IN ('Completed','Cancelled','Not Completed by user')
           AND i.closing_date IS NOT NULL
           AND i.closing_date < NOW()
         GROUP BY i.id";
$overdue = $mysqli->query($sql)->fetch_all(MYSQLI_ASSOC);

if (!$overdue) {
    echo "[" . date('Y-m-d H:i:s') . "] No overdue inquiries.\n";
    exit;
}

$perUser = [];
foreach ($overdue as $row) {
    foreach (array_filter(explode(',', (string)$row['user_ids'])) as $uid) {
        $perUser[(int)$uid][] = $row;
    }
}

$logIns  = $mysqli->prepare("INSERT IGNORE INTO overdue_alert_log (user_id, sent_on) VALUES (?, ?)");
$getUser = $mysqli->prepare("SELECT name, email FROM users WHERE id = ? AND is_active = 1");
$bell    = $mysqli->prepare("INSERT INTO notifications (user_id, inquiry_id, type, message) VALUES (?, ?, 'overdue', ?)");

$sentCount = 0;
foreach ($perUser as $uid => $rows) {
    $logIns->bind_param('is', $uid, $today);
    $logIns->execute();
    if ($logIns->affected_rows === 0) continue;

    $lines = [];
    foreach ($rows as $r) {
        $msg = 'Overdue: closing date ' . date('d M Y H:i', strtotime($r['closing_date'])) . ' has passed.';
        $iid = (int)$r['id'];
        $bell->bind_param('iis', $uid, $iid, $msg);
        $bell->execute();
        $lines[] = '- ' . inquiry_ref($r) . ' | ' . $r['inquiry_title']
                 . ' | closed ' . date('d M Y H:i', strtotime($r['closing_date']));
    }

    $count = count($rows);
    push_to_user($mysqli, $uid, 'IMS - Overdue inquiries',
        $count === 1 ? '1 inquiry is past its closing date.' : "$count inquiries are past their closing date.",
        APP_URL . '/inquiries/list.php');

    $getUser->bind_param('i', $uid);
    $getUser->execute();
    $user = $getUser->get_result()->fetch_assoc();
    if ($user && !empty($user['email'])) {
        $subject = "Overdue inquiries: $count need attention (" . date('d M Y') . ")";
        $body = "Hello {$user['name']},\n\n"
              . ($count === 1 ? "This inquiry is" : "$count inquiries are") . " past the closing date and still open:\n\n"
              . implode("\n", $lines)
              . "\n\nPlease update or close them.";
        send_smtp_email($user['email'], $subject, $body);
    }
    $sentCount++;
}

echo "[" . date('Y-m-d H:i:s') . "] Overdue inquiries: " . count($overdue) . ". Staff alerted: $sentCount\n";

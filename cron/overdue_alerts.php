<?php
/**
 * Daily overdue alerts.
 *
 * Once a day, emails everyone about open inquiries whose closing date has
 * passed:
 *   - each assigned staff member gets a list of THEIR overdue inquiries;
 *   - each admin (users who price inquiries) gets the full list.
 * One email per person per day (not one per inquiry), plus a bell
 * notification for each overdue inquiry.
 *
 * Safe to run more than once a day: the overdue_alert_log table remembers
 * who was already emailed today, so nobody gets a second email.
 *
 * Schedule once a day, e.g. every morning at 9:00:
 *   0 9 * * * php /var/www/vhosts/cat.com.pk/httpdocs/ims/cron/overdue_alerts.php >> /var/www/vhosts/cat.com.pk/logs/overdue.log 2>&1
 */
if (PHP_SAPI !== 'cli' && !isset($_GET['run'])) {
    // Block casual browser visits; cron runs it from the command line.
    http_response_code(403);
    exit('Run from cron (command line).');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mailer.php';

$today = date('Y-m-d');

// Remembers who was emailed on which day.
$mysqli->query("CREATE TABLE IF NOT EXISTS overdue_alert_log (
    user_id INT NOT NULL,
    sent_on DATE NOT NULL,
    PRIMARY KEY (user_id, sent_on)
)");

// 1. All open inquiries past their closing date, with every assigned user.
$sql = "SELECT i.id, i.system_ref_no, i.tender_reference_no, i.inquiry_title, i.closing_date, i.status,
               GROUP_CONCAT(DISTINCT au.id) AS user_ids,
               GROUP_CONCAT(DISTINCT au.name ORDER BY au.name SEPARATOR ', ') AS user_names
          FROM inquiries i
          LEFT JOIN inquiry_assignments ia ON ia.inquiry_id = i.id
          LEFT JOIN users au ON au.is_active = 1 AND (au.id = ia.user_id OR au.id = i.assigned_to)
         WHERE i.status NOT IN ('Completed','Cancelled')
           AND i.closing_date IS NOT NULL
           AND i.closing_date < NOW()
         GROUP BY i.id
         ORDER BY i.closing_date ASC";
$overdue = $mysqli->query($sql)->fetch_all(MYSQLI_ASSOC);

if (!$overdue) {
    echo "[" . date('Y-m-d H:i:s') . "] No overdue inquiries.\n";
    exit;
}

// 2. Build each person's list.
$perUser = [];   // user_id => [inquiry rows]
foreach ($overdue as $row) {
    foreach (array_filter(explode(',', (string)$row['user_ids'])) as $uid) {
        $perUser[(int)$uid][] = $row;
    }
}
$roles = PERMISSIONS()['inquiry_pricing'] ?? [];
if ($roles) {
    $list = implode(',', array_map(fn($r) => "'" . $mysqli->real_escape_string($r) . "'", $roles));
    $res = $mysqli->query("SELECT id FROM users WHERE is_active = 1 AND role IN ($list)");
    while ($a = $res->fetch_assoc()) {
        $perUser[(int)$a['id']] = $overdue;   // admins see everything
    }
}

// 3. Send one email per person (skip anyone already emailed today).
$sentCount = 0;
$getUser = $mysqli->prepare("SELECT name, email FROM users WHERE id = ? AND is_active = 1");
$logIns  = $mysqli->prepare("INSERT IGNORE INTO overdue_alert_log (user_id, sent_on) VALUES (?, ?)");
$bell    = $mysqli->prepare("INSERT INTO notifications (user_id, inquiry_id, type, message) VALUES (?, ?, 'overdue', ?)");

foreach ($perUser as $uid => $rows) {
    // Claim today's slot first; if it already exists, this person was done today.
    $logIns->bind_param('is', $uid, $today);
    $logIns->execute();
    if ($logIns->affected_rows === 0) continue;

    $getUser->bind_param('i', $uid);
    $getUser->execute();
    $user = $getUser->get_result()->fetch_assoc();
    if (!$user) continue;

    $lines = [];
    foreach ($rows as $r) {
        $daysLate = (int)floor((time() - strtotime($r['closing_date'])) / 86400);
        $ref = inquiry_ref($r);
        $lines[] = "- " . $ref . " | " . $r['inquiry_title']
                 . " | closed " . date('d M Y H:i', strtotime($r['closing_date']))
                 . " (" . ($daysLate < 1 ? 'today' : $daysLate . ' day' . ($daysLate === 1 ? '' : 's') . ' late') . ")"
                 . " | " . $r['status']
                 . " | Staff: " . ($r['user_names'] ?: 'Unassigned')
                 . "\n  " . APP_URL . "/inquiries/view.php?id=" . (int)$r['id'];

        $msg = 'Overdue: closing date ' . date('d M Y H:i', strtotime($r['closing_date'])) . ' has passed.';
        $iid = (int)$r['id'];
        $bell->bind_param('iis', $uid, $iid, $msg);
        $bell->execute();
    }

    $count = count($rows);
    $subject = "Overdue inquiries: $count need attention (" . date('d M Y') . ")";
    $body = "Hello {$user['name']},\n\n"
          . "The following " . ($count === 1 ? 'inquiry is' : "$count inquiries are") . " past the closing date and still open:\n\n"
          . implode("\n\n", $lines)
          . "\n\nPlease update or close them. This alert is sent once a day until they are completed or cancelled.";

    // One desktop pop-up per person (not one per inquiry).
    push_to_user($mysqli, $uid, 'IMS - Overdue inquiries',
        $count === 1 ? '1 inquiry is past its closing date.' : "$count inquiries are past their closing date.",
        APP_URL . '/inquiries/list.php');

    if (!empty($user['email'])) {
        send_smtp_email($user['email'], $subject, $body);
        $sentCount++;
    }
}

echo "[" . date('Y-m-d H:i:s') . "] Overdue inquiries: " . count($overdue) . ". Emails sent: $sentCount\n";

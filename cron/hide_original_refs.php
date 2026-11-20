<?php
/**
 * One-off: gives a generated reference to every inquiry that still uses its
 * original number as the staff-visible reference, and removes the old number
 * from the stored in-app notifications of non-admin users. The original number
 * stays in inquiries.original_inquiry_no for admins.
 *
 * Back up the database first. Command line only:
 *   php cron/hide_original_refs.php           (preview, changes nothing)
 *   php cron/hide_original_refs.php --apply   (makes the changes)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('Command line only.');
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$apply = in_array('--apply', $argv, true);
$rows = $mysqli->query("SELECT id, system_ref_no, tender_reference_no FROM inquiries
                         WHERE original_inquiry_no IS NOT NULL AND original_inquiry_no <> ''
                           AND system_ref_no = original_inquiry_no
                         ORDER BY id")->fetch_all(MYSQLI_ASSOC);

if (!$apply) {
    foreach ($rows as $r) {
        echo 'Inquiry ' . $r['id'] . ': ' . $r['system_ref_no'] . " would get a new reference\n";
    }
    echo count($rows) . " inquiries would change. Run with --apply after a backup.\n";
    exit;
}

$mysqli->begin_transaction();
try {
    $up = $mysqli->prepare("UPDATE inquiries SET system_ref_no = ? WHERE id = ?");
    $notes = $mysqli->prepare("UPDATE notifications n JOIN users u ON u.id = n.user_id
                                  SET n.message = REPLACE(n.message, ?, ?)
                                WHERE n.inquiry_id = ? AND u.role <> 'admin'");
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $newRef = generate_system_ref($mysqli);
        $up->bind_param('si', $newRef, $id);
        $up->execute();
        $shownRef = inquiry_ref(['tender_reference_no' => $r['tender_reference_no'], 'system_ref_no' => $newRef]);
        $notes->bind_param('ssi', $r['system_ref_no'], $shownRef, $id);
        $notes->execute();
        echo 'Inquiry ' . $id . ': ' . $r['system_ref_no'] . ' -> ' . $newRef . "\n";
    }
    $mysqli->commit();
} catch (Throwable $e) {
    $mysqli->rollback();
    fwrite(STDERR, 'Nothing was changed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo count($rows) . " inquiries updated.\n";

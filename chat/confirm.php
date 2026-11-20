<?php
/**
 * Runs (or discards) a change the AI assistant prepared, after the user
 * clicked Confirm or Cancel in the chat. The change itself comes from the
 * session, never from the browser, and permission is checked again here
 * because things may have changed since it was prepared.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/workflow.php';

header('Content-Type: application/json');

function confirm_reply(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (!is_logged_in()) confirm_reply(['error' => 'Please log in again.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    confirm_reply(['error' => 'Please refresh the page and try again.'], 400);
}

$me     = current_user();
$token  = (string)($_POST['token'] ?? '');
$action = $_SESSION['ai_pending'][$token] ?? null;
// One use only: remove it straight away, whatever happens next.
unset($_SESSION['ai_pending'][$token]);

if (!$action || (int)$action['user_id'] !== (int)$me['id'] || $action['created'] < time() - 600) {
    confirm_reply(['error' => 'This change has expired. Ask the assistant again.'], 410);
}

/** Notes the outcome in the chat history, so the assistant knows about it. */
function confirm_note(string $text): void {
    $_SESSION['ai_history'][] = ['role' => 'assistant', 'content' => $text];
}

if (($_POST['decision'] ?? '') !== 'confirm') {
    confirm_note('(The user cancelled: ' . $action['summary'] . ')');
    confirm_reply(['message' => 'Cancelled. Nothing was changed.']);
}

if ($action['type'] === 'edit_item') {
    $stmt = $mysqli->prepare("SELECT * FROM inquiries WHERE id = ?");
    $stmt->bind_param('i', $action['inquiry_id']);
    $stmt->execute();
    $inquiry = $stmt->get_result()->fetch_assoc();

    $check = $mysqli->prepare("SELECT id FROM inquiry_items WHERE id = ? AND inquiry_id = ?");
    $check->bind_param('ii', $action['item_id'], $action['inquiry_id']);
    $check->execute();
    if (!$inquiry || !$check->get_result()->fetch_assoc()) {
        confirm_reply(['error' => 'That inquiry or item no longer exists.'], 404);
    }
    if (!can_edit_inquiry_items($mysqli, $inquiry)) {
        confirm_reply(['error' => 'You can no longer edit items on this inquiry (it may have been closed).'], 403);
    }

    $error = update_inquiry_item($mysqli, (int)$action['inquiry_id'], (int)$action['item_id'], $action['fields']);
    if ($error) confirm_reply(['error' => $error], 400);

    confirm_note('(Saved after the user confirmed: ' . $action['summary'] . ')');
    confirm_reply(['message' => 'Saved. ' . $action['summary']]);
}

if ($action['type'] === 'create_inquiry') {
    if (!can('inquiry_create')) confirm_reply(['error' => 'Only an admin can create inquiries.'], 403);
    $cust = $mysqli->prepare("SELECT id FROM customers WHERE id = ?");
    $cust->bind_param('i', $action['data']['customer_id']);
    $cust->execute();
    if (!$cust->get_result()->fetch_assoc()) confirm_reply(['error' => 'That customer no longer exists.'], 404);

    $newId = create_inquiry_record($mysqli, $action['data'], $action['items'], (int)$me['id']);
    confirm_note('(Created after the user confirmed: ' . $action['summary'] . ')');
    confirm_reply(['message' => 'Created. ' . $action['summary'] . '. Open it: ' . APP_URL . '/inquiries/view.php?id=' . $newId]);
}

if ($action['type'] === 'delete_inquiry') {
    if (!can('inquiry_delete')) confirm_reply(['error' => 'Only an admin can delete inquiries.'], 403);
    $exists = $mysqli->prepare("SELECT id FROM inquiries WHERE id = ?");
    $exists->bind_param('i', $action['inquiry_id']);
    $exists->execute();
    if (!$exists->get_result()->fetch_assoc()) confirm_reply(['error' => 'That inquiry was already deleted.'], 404);

    // The same delete the inquiry page uses: records first, then files on disk.
    $files = delete_inquiry($mysqli, (int)$action['inquiry_id']);
    delete_inquiry_files($files);
    confirm_note('(Deleted after the user confirmed: ' . $action['summary'] . ')');
    confirm_reply(['message' => 'Deleted. The inquiry and its records are gone.']);
}

confirm_reply(['error' => 'Unknown action.'], 400);

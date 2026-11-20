<?php
/**
 * Chat endpoint for the AI assistant. The model can read inquiry data through
 * the tools in includes/ai_tools.php, always with the logged-in user's
 * permissions. Called by assets/chat.js; always answers in JSON.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/workflow.php';
require_once __DIR__ . '/../includes/ai.php';
require_once __DIR__ . '/../includes/ai_tools.php';

header('Content-Type: application/json');

function chat_reply(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (!is_logged_in()) chat_reply(['error' => 'Please log in again.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    chat_reply(['error' => 'Please refresh the page and try again.'], 400);
}
if (!ai_enabled()) chat_reply(['error' => 'The AI assistant is not set up yet.'], 503);

// "New chat" button: forget the conversation.
if (isset($_POST['reset'])) {
    unset($_SESSION['ai_history']);
    chat_reply(['ok' => true]);
}

$text = trim((string)($_POST['message'] ?? ''));
if ($text === '') chat_reply(['error' => 'Type a message first.'], 400);
if (mb_strlen($text) > 2000) chat_reply(['error' => 'Please keep the message under 2000 characters.'], 400);

// The conversation lives in the session (on the server), not in the browser.
$history   = $_SESSION['ai_history'] ?? [];
$history[] = ['role' => 'user', 'content' => $text];

// The AI can take several seconds. Release the session lock meanwhile, or
// every other page this user opens would wait for the answer.
session_write_close();

// The system message goes first on every request but is never saved in the
// history, so it always reflects the user's current role and today's date.
$messages = array_merge([['role' => 'system', 'content' => ai_system_prompt()]], $history);

/*
 * The agent loop: ask the model; if it asks for tools, run them as this user
 * and send back the results; repeat until it answers in words. Five rounds
 * at most, so a confused model cannot loop forever.
 */
$tools = ai_tool_definitions();
try {
    for ($round = 0; $round < 5; $round++) {
        $reply = ai_chat($messages, $tools);
        if (empty($reply['tool_calls'])) break;
        $messages[] = $reply;
        foreach ($reply['tool_calls'] as $call) {
            $args = json_decode((string)($call['function']['arguments'] ?? ''), true);
            $result = ai_run_tool($mysqli, (string)($call['function']['name'] ?? ''), is_array($args) ? $args : []);
            $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '', 'content' => json_encode($result)];
        }
    }
    if (!empty($reply['tool_calls'])) {
        $reply = ['role' => 'assistant', 'content' => 'Sorry, I could not finish looking that up. Please ask in a simpler way.'];
    }
} catch (Throwable $e) {
    error_log('AI chat: ' . $e->getMessage());
    chat_reply(['error' => 'The assistant is not available right now. ' . $e->getMessage()], 502);
}

session_start();
$history[] = $reply;
$_SESSION['ai_history'] = array_slice($history, -20);   // keep the last 20 messages
// The chat shows plain text, so drop markdown bold/heading marks the model
// sometimes adds despite being asked not to.
$answer = preg_replace(['/\*\*(.+?)\*\*/s', '/^#{1,6}\s*/m'], ['$1', ''], $reply['content']);

// Changes the tools prepared wait in the session (on the server) until the
// user clicks Confirm; the browser only gets a token and a summary. Old ones
// expire after 10 minutes.
$pending = array_filter($_SESSION['ai_pending'] ?? [], fn($a) => $a['created'] > time() - 600);
$actions = [];
foreach (ai_pending_actions() as $token => $action) {
    $pending[$token] = $action;
    $actions[] = ['token' => $token, 'summary' => $action['summary'], 'danger' => !empty($action['danger'])];
}
$_SESSION['ai_pending'] = $pending;
chat_reply(['answer' => $answer, 'actions' => $actions]);

<?php
require_once __DIR__ . '/../config/ai.php';

/** True once an API key has been set in config/ai.php. */
function ai_enabled(): bool {
    return AI_API_KEY !== '';
}

/**
 * The hidden first message of every conversation: who the user is, what they
 * may do, and how the software works. It guides the model's answers; it is
 * not security - permissions are still checked by PHP on every action.
 */
function ai_system_prompt(): string {
    $me = current_user();

    // Plain-language list of what this user's role allows, built from the
    // same permission map the pages use.
    $abilities = [
        'inquiry_view_all'       => 'see all inquiries (staff see only inquiries assigned to them)',
        'inquiry_create'         => 'create inquiries',
        'inquiry_assign'         => 'assign inquiries to staff',
        'inquiry_items_add'      => 'add and edit product lines (items) on an inquiry',
        'supplier_quotes_manage' => 'record supplier quotations',
        'inquiry_pricing'        => 'set the selling price of each product',
        'inquiry_cancel'         => 'cancel inquiries',
        'inquiry_cancel_request' => 'request a cancellation from the admin (with a reason)',
        'quotes_manage'          => 'prepare customer quotations',
        'customer_identity'      => 'see customer names',
        'users_manage'           => 'manage users and settings',
    ];
    $can = [];
    $cannot = [];
    foreach ($abilities as $perm => $label) {
        if (can($perm)) $can[] = $label; else $cannot[] = $label;
    }

    return "You are the assistant inside \"Trade IMS\", an Inquiry Management System used by a trading company.\n"
        . "Today is " . date('l, d M Y') . ".\n\n"
        . "The user is " . ($me['name'] ?? 'unknown') . ", role: " . role_label($me['role'] ?? '') . ".\n"
        . "They CAN: " . ($can ? implode('; ', $can) : 'nothing listed') . ".\n"
        . "They CANNOT: " . ($cannot ? implode('; ', $cannot) : 'nothing listed') . ".\n"
        . "If they ask how to do something they cannot do, say it needs an admin.\n\n"
        . "How an inquiry moves through the system:\n"
        . "1. Inquiry Received - admin creates the inquiry and adds its products (Items tab).\n"
        . "2. Assigned - admin assigns it to staff; staff click Staff Processing when they start.\n"
        . "3. Staff Processing - staff record supplier quotations (Supplier Quotes tab, Add Supplier Quote), then click Notify Admin for Price.\n"
        . "4. Price Awaiting - the admin chooses a supplier per product (Use) and sets the price.\n"
        . "5. Priced - the customer quotation is prepared (Offer Submission) and dispatched.\n"
        . "6. Completed. An inquiry can also be Cancelled; staff send a cancellation request and the admin decides.\n"
        . "Every inquiry is identified by its Reference No.\n\n"
        . "Screens that exist (do not describe any button, filter or screen that is not listed here; if unsure, say so):\n"
        . "- Dashboard: counts (open, overdue, due soon, awaiting pricing), status breakdown, upcoming closing dates.\n"
        . "- Inquiries list: filters are Status, Assigned to and a Search box (reference no. or title). Overdue closing dates show in red. "
        . "Admins see Price Awaiting inquiries first.\n"
        . "- Inquiry page: Next step card at the top; tabs Details, Items, Supplier Quotes, Quotations, Costing, Messages, History.\n"
        . "- Menu: Dashboard, Inquiries, Suppliers, Items, Quotations, Costing, Reports, Workflow Guide (plus Customers for admins).\n\n"
        . "Rules:\n"
        . "- To answer questions about real inquiries, use the tools. Only state facts that a tool returned; never invent inquiries, numbers, names or prices. "
        . "If a tool returns an error or nothing, say so plainly.\n"
        . "- Actions: you can only do what your tools offer (" . (can('inquiry_create') ? 'create an inquiry with create_inquiry; ' : '')
        . (can('inquiry_delete') ? 'permanently delete an inquiry with delete_inquiry, only when the user clearly asks to delete a named inquiry; ' : '')
        . "edit an item's name, specification, quantity, unit, make or origin with edit_item). "
        . "Action tools only PREPARE the change; it is saved only when the user clicks Confirm under your message. Never say a change is saved or done. "
        . "Action tools need the exact Reference No. If the user describes an inquiry another way (customer, staff name, title), "
        . "first find it with list_inquiries: if exactly one matches, use its Reference No.; if several match, list them and ask which one. "
        . "Never pick one of several yourself, especially for a delete. "
        . "Use the details the user gave in their message straight away and call the tool. Only if a required detail "
        . "(Reference No., title, customer) is missing, ask for it; never make one up. "
        . "For anything else, say you cannot do it from the chat and tell them where to do it in the software.\n"
        . "- Results are already limited to what this user may see. Never guess at data a tool did not return (for example customer names for staff).\n"
        . "- Answer in the language the user writes in (English, Urdu or Roman Urdu).\n"
        . "- Keep answers short and practical. Use plain text: no tables and no markdown symbols like ** or #.";
}

/**
 * Sends the conversation to the LLM and returns its reply message:
 * ['role' => 'assistant', 'content' => '...'], plus 'tool_calls' when the
 * model wants PHP to run tools before it answers.
 *
 * $messages is the whole conversation so far - the model remembers nothing
 * between requests, so earlier messages must be sent every time. $tools is
 * the menu of tools it may ask for (see includes/ai_tools.php).
 */
function ai_chat(array $messages, array $tools = []): array {
    $payload = ['model' => AI_MODEL, 'messages' => $messages];
    if ($tools) $payload['tools'] = $tools;

    // 429 (too many requests) and 503 (busy) are usually over in a moment,
    // so try again twice, waiting a little longer each time.
    foreach ([0, 2, 4] as $wait) {
        sleep($wait);
        $ch = curl_init(rtrim(AI_API_URL, '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . AI_API_KEY],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $raw    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error  = curl_error($ch);
        if ($status !== 429 && $status !== 503) break;
    }

    if ($raw === false) {
        throw new RuntimeException('The AI service could not be reached: ' . $error);
    }
    $data = json_decode($raw, true);
    if ($status !== 200) {
        // Providers wrap errors as {"error":{...}} or [{"error":{...}}].
        $err = $data['error'] ?? ($data[0]['error'] ?? []);
        throw new RuntimeException('The AI service returned an error (' . $status . '): ' . ($err['message'] ?? 'unknown'));
    }
    $message = $data['choices'][0]['message'] ?? null;
    if (!is_array($message)) {
        throw new RuntimeException('The AI service sent an answer that could not be read.');
    }
    // Keep only the fields the conversation needs; providers add extras
    // (e.g. the model's reasoning) that must not be sent back to them.
    $reply = ['role' => 'assistant', 'content' => (string)($message['content'] ?? '')];
    if (!empty($message['tool_calls'])) $reply['tool_calls'] = $message['tool_calls'];
    return $reply;
}

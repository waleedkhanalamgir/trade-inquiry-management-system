<?php
/**
 * Tools the AI assistant may ask PHP to run.
 *
 * The model never touches the database. It only picks a tool and its
 * arguments; ai_run_tool() runs it as the logged-in user, using the same
 * permission rules as the pages (inquiry_scope, can()), and returns only
 * what that user is allowed to see.
 *
 * Action tools never change anything themselves: they check permission and
 * prepare the change, which waits for the user to click Confirm in the chat
 * (chat/confirm.php does the actual save).
 */

/** The tool menu sent to the model: name, what it does, and its arguments. */
function ai_tool_definitions(): array {
    $tools = [
        [
            'type' => 'function',
            'function' => [
                'name'        => 'list_inquiries',
                'description' => 'List inquiries the user can see (staff: only their assigned ones), nearest closing date first. '
                               . 'Use for questions like "my inquiries", "overdue", "due this week", "price awaiting", or a search by title/reference.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'filter' => [
                            'type'        => 'string',
                            'enum'        => ['open', 'overdue', 'due_soon', 'all'],
                            'description' => 'open = not completed/cancelled (default); overdue = open and past closing date; due_soon = open and closing within 3 days; all = any status.',
                        ],
                        'status' => [
                            'type'        => 'string',
                            'enum'        => inquiry_statuses(),
                            'description' => 'Only inquiries in this exact status.',
                        ],
                        'search' => [
                            'type'        => 'string',
                            'description' => 'Part of a Reference No. or title.',
                        ],
                        'assigned_to' => [
                            'type'        => 'string',
                            'description' => 'Part of the name of the staff member the inquiry is assigned to.',
                        ],
                    ],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name'        => 'get_inquiry',
                'description' => 'Full details of one inquiry by its Reference No.: status, closing date, assigned staff, items with quantities, supplier quotation summary.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'ref' => ['type' => 'string', 'description' => 'The Reference No. exactly as the user gave it.'],
                    ],
                    'required'   => ['ref'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name'        => 'edit_item',
                'description' => 'Prepare a change to one product line (item) of an inquiry: name, specification, quantity, unit, make or origin. '
                               . 'Nothing is saved until the user clicks Confirm in the chat. Only pass the fields the user wants to change.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'ref'           => ['type' => 'string', 'description' => 'Reference No. of the inquiry.'],
                        'item'          => ['type' => 'string', 'description' => 'Current name of the item to change, as the user called it.'],
                        'item_name'     => ['type' => 'string', 'description' => 'New item name.'],
                        'specification' => ['type' => 'string', 'description' => 'New specification.'],
                        'quantity'      => ['type' => 'number', 'description' => 'New quantity, greater than zero.'],
                        'unit'          => ['type' => 'string', 'description' => 'New unit, e.g. pcs, kg, set.'],
                        'make'          => ['type' => 'string', 'description' => 'New required make/brand.'],
                        'origin'        => ['type' => 'string', 'description' => 'New required origin/country.'],
                    ],
                    'required'   => ['ref', 'item'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name'        => 'inquiry_counts',
                'description' => 'How many inquiries the user can see in each status, plus how many are overdue. Use for "how many" or summary questions.',
                'parameters'  => ['type' => 'object', 'properties' => new stdClass()],
            ],
        ],
    ];

    // Searching by customer is offered only to users allowed to see customers.
    if (can('customer_identity')) {
        $tools[0]['function']['parameters']['properties']['customer'] = [
            'type'        => 'string',
            'description' => 'Part of the customer name.',
        ];
    }

    // Tools for actions this user may not do are left out entirely, so the
    // model does not even know they exist. PHP checks again when they run.
    if (can('inquiry_create')) {
        $tools[] = [
            'type' => 'function',
            'function' => [
                'name'        => 'create_inquiry',
                'description' => 'Prepare a new inquiry. Nothing is saved until the user clicks Confirm in the chat. '
                               . 'Ask the user for the Reference No., title and customer if they did not give them; do not make them up.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'ref'          => ['type' => 'string', 'description' => 'Reference No. (required).'],
                        'title'        => ['type' => 'string', 'description' => 'Inquiry title (required).'],
                        'customer'     => ['type' => 'string', 'description' => 'Customer name as the user said it (required).'],
                        'closing_date' => ['type' => 'string', 'description' => 'Closing date and time as YYYY-MM-DD HH:MM, if given.'],
                        'currency'     => ['type' => 'string', 'enum' => app_currencies()],
                        'description'  => ['type' => 'string'],
                        'items'        => [
                            'type'  => 'array',
                            'description' => 'Product lines, if the user listed any.',
                            'items' => [
                                'type'       => 'object',
                                'properties' => [
                                    'name'          => ['type' => 'string'],
                                    'quantity'      => ['type' => 'number'],
                                    'unit'          => ['type' => 'string'],
                                    'specification' => ['type' => 'string'],
                                ],
                                'required'   => ['name'],
                            ],
                        ],
                    ],
                    'required'   => ['ref', 'title', 'customer'],
                ],
            ],
        ];
    }
    if (can('inquiry_delete')) {
        $tools[] = [
            'type' => 'function',
            'function' => [
                'name'        => 'delete_inquiry',
                'description' => 'Prepare the PERMANENT deletion of one inquiry and everything linked to it. '
                               . 'Use only when the user clearly asks to delete a specific inquiry by its Reference No. '
                               . 'Nothing is deleted until the user clicks Delete permanently in the chat.',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'ref' => ['type' => 'string', 'description' => 'Reference No. of the inquiry to delete.'],
                    ],
                    'required'   => ['ref'],
                ],
            ],
        ];
    }
    return $tools;
}

/** Runs one tool for the logged-in user and returns a small, JSON-ready result. */
function ai_run_tool(mysqli $mysqli, string $name, array $args): array {
    switch ($name) {
        case 'list_inquiries': return ai_tool_list_inquiries($mysqli, $args);
        case 'get_inquiry':    return ai_tool_get_inquiry($mysqli, (string)($args['ref'] ?? ''));
        case 'inquiry_counts': return ai_tool_inquiry_counts($mysqli);
        case 'edit_item':      return ai_tool_edit_item($mysqli, $args);
        case 'create_inquiry': return ai_tool_create_inquiry($mysqli, $args);
        case 'delete_inquiry': return ai_tool_delete_inquiry($mysqli, $args);
    }
    return ['error' => 'Unknown tool: ' . $name];
}

/**
 * Changes waiting for the user's Confirm, collected while the tools run.
 * chat/api.php stores them in the session and shows them in the chat.
 * Pass an action to add it; call with no argument to read them all.
 */
function ai_pending_actions(?array $add = null): array {
    static $actions = [];
    if ($add !== null) $actions[bin2hex(random_bytes(12))] = $add;
    return $actions;
}

/** One inquiry by Reference No., only if this user can see it. */
function ai_find_inquiry(mysqli $mysqli, string $ref): ?array {
    $ref = trim($ref);
    if ($ref === '') return null;
    $scope = inquiry_scope($mysqli);
    $stmt = $mysqli->prepare("SELECT i.*, c.name AS customer_name FROM inquiries i
                                LEFT JOIN customers c ON c.id = i.customer_id
                               WHERE (i.tender_reference_no = ? OR i.system_ref_no = ?) AND $scope
                               ORDER BY i.id DESC LIMIT 1");
    $stmt->bind_param('ss', $ref, $ref);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function ai_tool_list_inquiries(mysqli $mysqli, array $args): array {
    // Same rule as the inquiry list: staff only see inquiries assigned to them.
    $where  = inquiry_scope($mysqli);
    $params = [];
    $types  = '';

    $filter = $args['filter'] ?? 'open';
    if ($filter !== 'all') $where .= " AND i.status NOT IN ('Completed','Cancelled')";
    if ($filter === 'overdue')  $where .= " AND i.closing_date IS NOT NULL AND i.closing_date < NOW()";
    if ($filter === 'due_soon') $where .= " AND i.closing_date >= NOW() AND i.closing_date <= DATE_ADD(NOW(), INTERVAL 3 DAY)";

    if (!empty($args['status']) && in_array($args['status'], inquiry_statuses(), true)) {
        $where .= " AND i.status = ?";
        $params[] = $args['status'];
        $types .= 's';
    }
    $search = trim((string)($args['search'] ?? ''));
    if ($search !== '') {
        $where .= " AND (i.tender_reference_no LIKE ? OR i.system_ref_no LIKE ? OR i.inquiry_title LIKE ?)";
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like);
        $types .= 'sss';
    }
    $staff = trim((string)($args['assigned_to'] ?? ''));
    if ($staff !== '') {
        $where .= " AND EXISTS (SELECT 1 FROM users su
                                 WHERE su.name LIKE ?
                                   AND (su.id = i.assigned_to
                                        OR EXISTS (SELECT 1 FROM inquiry_assignments sa WHERE sa.inquiry_id = i.id AND sa.user_id = su.id)))";
        $params[] = '%' . $staff . '%';
        $types .= 's';
    }
    $canSeeCustomer = can('customer_identity');
    $customer = $canSeeCustomer ? trim((string)($args['customer'] ?? '')) : '';
    if ($customer !== '') {
        $where .= " AND c.name LIKE ?";
        $params[] = '%' . $customer . '%';
        $types .= 's';
    }

    $stmt = $mysqli->prepare("SELECT i.id, i.tender_reference_no, i.system_ref_no, i.inquiry_title, i.status, i.closing_date,
                                     c.name AS customer_name,
                                     (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ')
                                        FROM inquiry_assignments ia JOIN users u ON u.id = ia.user_id
                                       WHERE ia.inquiry_id = i.id) AS assigned_names
                                FROM inquiries i
                                LEFT JOIN customers c ON c.id = i.customer_id
                               WHERE $where
                               ORDER BY i.closing_date IS NULL, i.closing_date ASC LIMIT 15");
    if ($params) $stmt->bind_param($types, ...$params);
    $stmt->execute();

    $rows = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $row = [
            'ref'          => inquiry_ref($r),
            'title'        => $r['inquiry_title'],
            'status'       => $r['status'],
            'closing_date' => $r['closing_date'] ? date('d M Y H:i', strtotime($r['closing_date'])) : 'not set',
            'overdue'      => $r['closing_date'] && strtotime($r['closing_date']) < time() && is_open_status($r['status']),
            'assigned_to'  => $r['assigned_names'] ?: 'unassigned',
        ];
        if ($canSeeCustomer) $row['customer'] = $r['customer_name'] ?: 'not set';
        $rows[] = $row;
    }
    return ['count' => count($rows), 'note' => count($rows) === 15 ? 'Only the first 15 are shown.' : '', 'inquiries' => $rows];
}

function ai_tool_get_inquiry(mysqli $mysqli, string $ref): array {
    if (trim($ref) === '') return ['error' => 'No Reference No. given.'];
    $inq = ai_find_inquiry($mysqli, $ref);
    // Missing and "not yours" give the same answer, so nothing leaks.
    if (!$inq) return ['error' => 'No inquiry with Reference No. "' . $ref . '" that this user can see.'];
    $id = (int)$inq['id'];

    $names = $mysqli->prepare("SELECT u.name FROM inquiry_assignments ia JOIN users u ON u.id = ia.user_id WHERE ia.inquiry_id = ? ORDER BY u.name");
    $names->bind_param('i', $id);
    $names->execute();
    $assigned = array_column($names->get_result()->fetch_all(MYSQLI_ASSOC), 'name');

    $itemStmt = $mysqli->prepare(
        "SELECT ii.item_name, ii.specification, ii.quantity, ii.unit, ii.admin_price, ii.admin_price_currency,
                COUNT(sq.id) AS supplier_quotes, MIN(sq.quoted_price) AS lowest_quote
           FROM inquiry_items ii
           LEFT JOIN supplier_quotations sq ON sq.inquiry_item_id = ii.id
          WHERE ii.inquiry_id = ?
          GROUP BY ii.id ORDER BY ii.id");
    $itemStmt->bind_param('i', $id);
    $itemStmt->execute();
    $items = [];
    foreach ($itemStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $it) {
        $items[] = [
            'name'            => $it['item_name'],
            'specification'   => $it['specification'] ?: '',
            'quantity'        => qty_input_value($it['quantity']) . ($it['unit'] ? ' ' . $it['unit'] : ''),
            'supplier_quotes' => (int)$it['supplier_quotes'],
            'lowest_quote'    => $it['lowest_quote'] !== null ? (float)$it['lowest_quote'] : null,
            'admin_price'     => $it['admin_price'] !== null
                ? ($it['admin_price_currency'] ?: $inq['currency']) . ' ' . money((float)$it['admin_price'])
                : 'not set',
        ];
    }

    $result = [
        'ref'              => inquiry_ref($inq),
        'title'            => $inq['inquiry_title'],
        'status'           => $inq['status'],
        'closing_date'     => $inq['closing_date'] ? date('d M Y H:i', strtotime($inq['closing_date'])) : 'not set',
        'overdue'          => $inq['closing_date'] && strtotime($inq['closing_date']) < time() && is_open_status($inq['status']),
        'assigned_to'      => $assigned ?: 'unassigned',
        'currency'         => $inq['currency'],
        'items'            => $items,
        'cancellation_requested' => trim((string)($inq['cancel_request_reason'] ?? '')) !== '',
        'link'             => APP_URL . '/inquiries/view.php?id=' . $id,
    ];
    // Admin-only details are added only for users allowed to see them, so
    // the model never receives them for staff.
    if (can('customer_identity')) $result['customer'] = $inq['customer_name'] ?: 'not set';
    if (can('inquiry_view_all') && !empty($inq['original_inquiry_no'])) $result['original_inquiry_no'] = $inq['original_inquiry_no'];
    if ($inq['status'] === 'Cancelled') $result['cancel_reason'] = $inq['cancel_reason'];
    return $result;
}

function ai_tool_inquiry_counts(mysqli $mysqli): array {
    $scope = inquiry_scope($mysqli);
    $counts = [];
    $res = $mysqli->query("SELECT i.status, COUNT(*) c FROM inquiries i WHERE $scope GROUP BY i.status");
    while ($r = $res->fetch_assoc()) $counts[$r['status']] = (int)$r['c'];
    $overdue = (int)$mysqli->query("SELECT COUNT(*) c FROM inquiries i WHERE $scope
                                      AND i.status NOT IN ('Completed','Cancelled')
                                      AND i.closing_date IS NOT NULL AND i.closing_date < NOW()")->fetch_assoc()['c'];
    return ['by_status' => $counts, 'overdue_open' => $overdue, 'total' => array_sum($counts)];
}

function ai_tool_edit_item(mysqli $mysqli, array $args): array {
    $inq = ai_find_inquiry($mysqli, (string)($args['ref'] ?? ''));
    if (!$inq) return ['error' => 'No inquiry with Reference No. "' . ($args['ref'] ?? '') . '" that this user can see.'];
    if (!can_edit_inquiry_items($mysqli, $inq)) {
        return ['error' => is_open_status($inq['status'])
            ? 'This user is not allowed to edit items on this inquiry.'
            : 'The inquiry is ' . $inq['status'] . ', so its items cannot be changed.'];
    }

    // Find the item by name: exact match first, then a single partial match.
    $st = $mysqli->prepare("SELECT id, item_name, specification, quantity, unit, required_make, required_origin
                              FROM inquiry_items WHERE inquiry_id = ? ORDER BY id");
    $st->bind_param('i', $inq['id']);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $want = mb_strtolower(trim((string)($args['item'] ?? '')));
    $exact = array_values(array_filter($items, fn($it) => mb_strtolower(trim($it['item_name'])) === $want));
    $partial = $want === '' ? [] : array_values(array_filter($items, fn($it) => str_contains(mb_strtolower($it['item_name']), $want)));
    $matches = $exact ?: $partial;
    if (count($matches) !== 1) {
        return ['error' => (count($matches) === 0 ? 'No item matches "' . ($args['item'] ?? '') . '".' : 'More than one item matches.')
            . ' Items on this inquiry: ' . implode(', ', array_column($items, 'item_name')) . '. Ask the user which one.'];
    }
    $item = $matches[0];

    // Start from the current values and apply only what the user asked for.
    $current = [
        'item_name'       => $item['item_name'],
        'specification'   => (string)$item['specification'],
        'quantity'        => qty_input_value($item['quantity']),
        'unit'            => (string)$item['unit'],
        'required_make'   => (string)$item['required_make'],
        'required_origin' => (string)$item['required_origin'],
    ];
    $argNames = ['item_name' => 'item_name', 'specification' => 'specification', 'quantity' => 'quantity',
                 'unit' => 'unit', 'make' => 'required_make', 'origin' => 'required_origin'];
    $labels = ['item_name' => 'Name', 'specification' => 'Specification', 'quantity' => 'Qty',
               'unit' => 'Unit', 'required_make' => 'Make', 'required_origin' => 'Origin'];
    $new = $current;
    $changes = [];
    foreach ($argNames as $arg => $field) {
        if (!array_key_exists($arg, $args)) continue;
        $value = $field === 'quantity' ? qty_input_value($args[$arg]) : trim((string)$args[$arg]);
        if ($value === $current[$field]) continue;
        $new[$field] = $value;
        $changes[] = $labels[$field] . ': "' . ($current[$field] === '' ? '-' : $current[$field]) . '" -> "' . ($value === '' ? '-' : $value) . '"';
    }
    if (!$changes) return ['error' => 'Nothing to change: the values given are the same as the current ones.'];
    if ($new['item_name'] === '') return ['error' => 'The item name cannot be empty.'];
    if (!is_numeric($new['quantity']) || (float)$new['quantity'] <= 0) return ['error' => 'The quantity must be greater than zero.'];

    $summary = 'Edit item "' . $item['item_name'] . '" on ' . inquiry_ref($inq) . ': ' . implode('; ', $changes);
    ai_pending_actions([
        'type'        => 'edit_item',
        'user_id'     => (int)current_user()['id'],
        'created'     => time(),
        'inquiry_id'  => (int)$inq['id'],
        'item_id'     => (int)$item['id'],
        'fields'      => $new,
        'summary'     => $summary,
    ]);
    return ['status' => 'waiting_for_confirmation', 'summary' => $summary,
            'note' => 'Nothing is saved yet. Tell the user to check the change and click Confirm (or Cancel) below your message.'];
}

function ai_tool_create_inquiry(mysqli $mysqli, array $args): array {
    if (!can('inquiry_create')) return ['error' => 'Only an admin can create inquiries.'];

    $ref   = trim((string)($args['ref'] ?? ''));
    $title = trim((string)($args['title'] ?? ''));
    $customerName = trim((string)($args['customer'] ?? ''));
    $missing = array_keys(array_filter(['Reference No.' => $ref, 'title' => $title, 'customer' => $customerName], fn($v) => $v === ''));
    if ($missing) return ['error' => 'Missing: ' . implode(', ', $missing) . '. Ask the user for it.'];

    // The customer must already exist: exact name first, then one partial match.
    $like = '%' . $customerName . '%';
    $st = $mysqli->prepare("SELECT id, name FROM customers WHERE name = ? OR name LIKE ? ORDER BY (name = ?) DESC, name LIMIT 6");
    $st->bind_param('sss', $customerName, $like, $customerName);
    $st->execute();
    $found = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $exact = array_values(array_filter($found, fn($c) => mb_strtolower($c['name']) === mb_strtolower($customerName)));
    $matches = $exact ?: $found;
    if (count($matches) !== 1) {
        return ['error' => count($matches) === 0
            ? 'No customer named "' . $customerName . '". It must be added under Customers first.'
            : 'Several customers match: ' . implode(', ', array_column($matches, 'name')) . '. Ask the user which one.'];
    }
    $customer = $matches[0];

    $closing = null;
    if (trim((string)($args['closing_date'] ?? '')) !== '') {
        $ts = strtotime((string)$args['closing_date']);
        if (!$ts) return ['error' => 'The closing date "' . $args['closing_date'] . '" is not a valid date.'];
        $closing = date('Y-m-d H:i:s', $ts);
    }
    $currency = strtoupper(trim((string)($args['currency'] ?? ''))) ?: 'USD';
    if (!is_app_currency($currency)) return ['error' => 'Unsupported currency. Use one of: ' . implode(', ', app_currencies()) . '.'];

    $items = [];
    foreach ((array)($args['items'] ?? []) as $it) {
        $name = trim((string)($it['name'] ?? ''));
        if ($name === '') continue;
        $qty = (float)($it['quantity'] ?? 1);
        $items[] = ['name' => $name, 'spec' => trim((string)($it['specification'] ?? '')), 'qty' => $qty > 0 ? $qty : 1,
                    'unit' => trim((string)($it['unit'] ?? '')), 'make' => '', 'origin' => ''];
    }

    $summary = 'Create inquiry ' . $ref . ' "' . $title . '" for ' . $customer['name']
        . ($closing ? ', closing ' . date('d M Y H:i', strtotime($closing)) : ', no closing date')
        . ', ' . $currency
        . ($items ? ', items: ' . implode('; ', array_map(fn($i) => $i['name'] . ' x ' . qty_input_value($i['qty']) . ($i['unit'] ? ' ' . $i['unit'] : ''), $items)) : ', no items');
    ai_pending_actions([
        'type'    => 'create_inquiry',
        'user_id' => (int)current_user()['id'],
        'created' => time(),
        'data'    => [
            'tender_reference_no' => $ref,
            'inquiry_title'       => $title,
            'customer_id'         => (int)$customer['id'],
            'closing_date'        => $closing,
            'currency'            => $currency,
            'description'         => trim((string)($args['description'] ?? '')),
        ],
        'items'   => $items,
        'summary' => $summary,
    ]);
    return ['status' => 'waiting_for_confirmation', 'summary' => $summary,
            'note' => 'Nothing is saved yet. Tell the user to check the details and click Confirm (or Cancel) below your message.'];
}

function ai_tool_delete_inquiry(mysqli $mysqli, array $args): array {
    if (!can('inquiry_delete')) return ['error' => 'Only an admin can delete inquiries.'];
    $inq = ai_find_inquiry($mysqli, (string)($args['ref'] ?? ''));
    if (!$inq) return ['error' => 'No inquiry with Reference No. "' . ($args['ref'] ?? '') . '".'];

    $summary = 'PERMANENTLY delete inquiry ' . inquiry_ref($inq) . ' "' . $inq['inquiry_title'] . '" (' . $inq['status'] . ')'
        . ' and everything linked to it: items, notes, supplier quotes, quotations, costing and uploaded files. This cannot be undone.';
    ai_pending_actions([
        'type'       => 'delete_inquiry',
        'danger'     => true,
        'user_id'    => (int)current_user()['id'],
        'created'    => time(),
        'inquiry_id' => (int)$inq['id'],
        'summary'    => $summary,
    ]);
    return ['status' => 'waiting_for_confirmation', 'summary' => $summary,
            'note' => 'Nothing is deleted yet. Warn the user this is permanent and that they must click Delete permanently below your message to go ahead.'];
}

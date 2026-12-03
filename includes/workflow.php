<?php
/**
 * RFQ -> supplier quote -> costing -> customer quotation workflow support.
 *
 * Everything in here exists to stop the three sub-pipelines
 * (inquiries.status, rfqs.status, customer_quotations.status) from drifting
 * apart. Before this file, each page hand-rolled its own guard list and the
 * copies had drifted: recording a supplier quote could silently rewind an
 * inquiry that an admin had already authorised, and creating a quotation
 * could skip the pricing gate entirely.
 *
 * Rules of the house:
 *   1. advance_inquiry_status() is the ONLY way a non-workflow page moves an
 *      inquiry. It refuses to move an inquiry backwards.
 *   2. inquiry_next_step() is the ONLY source of "what do I do now", so the
 *      answer is the same on every screen.
 *   3. A supplier price is never comparable to another until currency and
 *      price basis are considered - see quote_comparison().
 */

require_once __DIR__ . '/functions.php';

/* ---------------------------------------------------------------
 * Shared vocabularies
 * ------------------------------------------------------------- */

/** Currencies the app supports. Anything else is rejected, not stored. */
function app_currencies(): array {
    return ['USD', 'EUR', 'GBP', 'PKR', 'AED', 'SAR', 'CNY'];
}

function is_app_currency(?string $c): bool {
    return $c !== null && in_array(strtoupper(trim($c)), app_currencies(), true);
}

/**
 * Incoterms-style price bases, cheapest landed scope first. The ordering is
 * what makes them comparable: a CIF price includes freight and insurance to
 * the named port, an EXW price includes neither, so an EXW figure is not
 * simply "cheaper" than a CIF one - it is a different scope of supply.
 */
function price_bases(): array {
    return ['EXW', 'FOB', 'CIF', 'CFR'];
}

/** Which bases are strictly broader than a given one (i.e. include more). */
function price_basis_includes(string $basis, string $narrower): array {
    $order = array_flip(price_bases());
    $a = $order[strtoupper($basis)] ?? null;
    $b = $order[strtoupper($narrower)] ?? null;
    if ($a === null || $b === null) return [];
    $includes = [];
    for ($i = $a + 1; $i < count(price_bases()); $i++) {
        $includes[] = price_bases()[$i];
    }
    return $includes;
}

/** How a supplier price reached us. 'Written' means there is a document. */
function quote_sources(): array {
    return ['Written', 'Email', 'Phone', 'Verbal', 'Portal'];
}

function is_quote_source(?string $s): bool {
    return $s !== null && in_array($s, quote_sources(), true);
}

/* ---------------------------------------------------------------
 * Status ownership
 * ------------------------------------------------------------- */

/**
 * The one ordered list of inquiry stages. $stageOrder in the views and
 * inquiry_next_step() below both read from here so the progress bar and
 * the advice can never disagree.
 */
function inquiry_stage_order(): array {
    return ['Inquiry Received', 'Assigned', 'Staff Processing', 'Priced', 'Completed'];
}

function inquiry_stage_index(string $status): int {
    // Legacy statuses no longer used as steps sit on the stage they belong to.
    $legacy = ['Price Awaiting' => 'Staff Processing', 'Offer Submitted' => 'Priced'];
    $i = array_search($legacy[$status] ?? $status, inquiry_stage_order(), true);
    return $i === false ? -1 : (int)$i;
}

/**
 * The single writer for inquiries.status.
 *
 * Refuses to move an inquiry backwards (a late supplier quote must never
 * drag a priced inquiry back to Staff Processing) and refuses to touch a
 * cancelled/closed inquiry. Returns true only if the row actually changed,
 * so callers can decide whether a notification is warranted.
 *
 * $force is only for the explicit reopen path, which is a deliberate
 * user action with its own audit entry.
 */
function advance_inquiry_status(mysqli $mysqli, int $inquiryId, string $newStatus, int $userId, bool $force = false): bool {
    $stmt = $mysqli->prepare("SELECT status FROM inquiries WHERE id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) return false;

    $old = (string)$row['status'];
    if ($old === $newStatus) return false;
    if (!$force) {
        if (is_terminal_status($old)) return false;
        // Pending Clarification is a side branch, not a step back: moving out
        // of it to Staff Processing is legitimate.
        if ($old === 'Pending Clarification') {
            if (!in_array($newStatus, ['Staff Processing'], true)) return false;
        } elseif (inquiry_stage_index($newStatus) <= inquiry_stage_index($old)) {
            return false;
        }
    }

    set_inquiry_status($mysqli, $inquiryId, $newStatus, $userId);
    return true;
}

/* ---------------------------------------------------------------
 * Supplier-quote collection and comparison
 * ------------------------------------------------------------- */

/**
 * How far along the RFQ step is, for one inquiry.
 * Returned as counts the UI can render as "3 of 5 suppliers quoted" plus a
 * per-product breakdown, so nobody has to count rows by hand.
 */
function rfq_progress(mysqli $mysqli, int $inquiryId): array {
    $res = $mysqli->prepare(
        "SELECT
            COUNT(DISTINCT r.supplier_id)                                     AS asked,
            COUNT(DISTINCT CASE WHEN sq.id IS NOT NULL THEN r.supplier_id END) AS quoted,
            COUNT(DISTINCT CASE WHEN r.status = 'Quote Received' THEN r.supplier_id END) AS closed_out,
            COUNT(DISTINCT CASE WHEN r.status = 'Void' THEN r.supplier_id END) AS voided
         FROM rfqs r
         LEFT JOIN rfq_items ri   ON ri.rfq_id = r.id
         LEFT JOIN supplier_quotations sq
                ON sq.rfq_id = r.id AND sq.inquiry_item_id = ri.inquiry_item_id
         WHERE r.inquiry_id = ?"
    );
    $res->bind_param('i', $inquiryId);
    $res->execute();
    $row = $res->get_result()->fetch_assoc() ?: [];
    return [
        'asked'      => (int)($row['asked'] ?? 0),
        'quoted'     => (int)($row['quoted'] ?? 0),
        'pending'    => max(0, (int)($row['asked'] ?? 0) - (int)($row['quoted'] ?? 0)),
        'voided'     => (int)($row['voided'] ?? 0),
        'all_asked'  => (int)($row['asked'] ?? 0) > 0,
    ];
}

/**
 * Per-product quote state for one inquiry, used by the RFQs tab and the
 * next-step panel. $progress[productId] = asked/quoted/awarded/best.
 */
function rfq_product_progress(mysqli $mysqli, int $inquiryId): array {
    $res = $mysqli->prepare(
        "SELECT ii.id AS item_id, ii.item_name, ii.quantity, ii.unit,
                COUNT(DISTINCT r.supplier_id) AS asked,
                COUNT(DISTINCT sq.supplier_id) AS quoted,
                MAX(sq.is_awarded) AS awarded
         FROM inquiry_items ii
         LEFT JOIN rfq_items ri ON ri.inquiry_item_id = ii.id
         LEFT JOIN rfqs r       ON r.id = ri.rfq_id AND r.status NOT IN ('Void')
         LEFT JOIN supplier_quotations sq ON sq.inquiry_item_id = ii.id
         WHERE ii.inquiry_id = ?
         GROUP BY ii.id
         ORDER BY ii.id ASC"
    );
    $res->bind_param('i', $inquiryId);
    $res->execute();
    $out = [];
    $result = $res->get_result();
    while ($r = $result->fetch_assoc()) {
        $out[(int)$r['item_id']] = [
            'item_id'  => (int)$r['item_id'],
            'item_name'=> (string)$r['item_name'],
            'quantity' => (float)$r['quantity'],
            'unit'     => (string)$r['unit'],
            'asked'    => (int)$r['asked'],
            'quoted'   => (int)$r['quoted'],
            'awarded'  => (int)$r['awarded'] === 1,
        ];
    }
    return $out;
}

/**
 * All supplier quotes recorded against one inquiry product, annotated with
 * what the UI needs to compare them honestly:
 *
 *   comparable   - same currency AND same price basis as the cheapest
 *                  quote, so its number can be ranked against that one.
 *   not_comparable_reason - why not, in words.
 *   delta_pct    - % above the comparable low, or null if not comparable.
 *   flags        - machine-readable warnings (BASIS_MISMATCH, CURRENCY_MISMATCH,
 *                  EXPIRED, OUTLIER, NO_SOURCE, ZERO_PRICE).
 *
 * Ranking across mixed currencies/bases would silently produce a wrong
 * "cheapest supplier", so unrankable rows are returned with their raw values
 * intact and are excluded from the low/award suggestion instead.
 */
function quote_comparison(array $quotes): array {
    $bases   = price_bases();
    $ordinal = array_flip($bases);

    $usable = [];
    foreach ($quotes as &$q) {
        $q['quoted_price'] = (float)($q['quoted_price'] ?? 0);
        $q['currency']     = strtoupper(trim((string)($q['currency'] ?? '')));
        $q['price_basis']  = strtoupper(trim((string)($q['price_basis'] ?? '')));
        $q['flags']        = [];
        if ($q['quoted_price'] <= 0) $q['flags'][] = 'ZERO_PRICE';
        if (!is_app_currency($q['currency'])) $q['flags'][] = 'CURRENCY_MISMATCH';
        if (!isset($ordinal[$q['price_basis']])) $q['flags'][] = 'BASIS_MISMATCH';
        if (!empty($q['valid_until']) && strtotime($q['valid_until']) < strtotime(date('Y-m-d'))) {
            $q['flags'][] = 'EXPIRED';
        }
        if (empty($q['quote_source'])) $q['flags'][] = 'NO_SOURCE';
        if ($q['quoted_price'] > 0 && $q['currency'] !== '' && isset($ordinal[$q['price_basis']])) {
            $usable[] = $q;
        }
    }
    unset($q);

    if (!$usable) {
        foreach ($quotes as &$q) {
            $q['comparable'] = false;
            $q['delta_pct']  = null;
            $q['flags']      = $q['flags'] ?? [];
        }
        unset($q);
        return ['rows' => $quotes, 'low' => null, 'currency_mixed' => false, 'basis_mixed' => false];
    }

    // The reference scope for ranking: the currency + basis of the lowest
    // raw figure. Anything priced on a different scope is flagged rather
    // than ranked, because "lower" is meaningless across scopes.
    $lowRow = $usable[0];
    foreach ($usable as $q) {
        if ($q['quoted_price'] < $lowRow['quoted_price']) $lowRow = $q;
    }
    $refCurrency = $lowRow['currency'];
    $refBasis    = $lowRow['price_basis'];

    $currencies = array_unique(array_column($usable, 'currency'));
    $basesUsed  = array_unique(array_column($usable, 'price_basis'));

    $lowestComparable = null;
    foreach ($usable as $q) {
        if ($q['currency'] === $refCurrency && $q['price_basis'] === $refBasis) {
            if ($lowestComparable === null || $q['quoted_price'] < $lowestComparable) $lowestComparable = $q['quoted_price'];
        }
    }

    foreach ($quotes as &$q) {
        $q['comparable'] = ($q['currency'] === $refCurrency && $q['price_basis'] === $refBasis
                            && $q['quoted_price'] > 0);
        if ($q['comparable'] && $lowestComparable) {
            $q['delta_pct'] = $lowestComparable > 0
                ? round((($q['quoted_price'] - $lowestComparable) / $lowestComparable) * 100, 1)
                : 0.0;
        } else {
            $q['delta_pct'] = null;
            $q['flags'][] = $q['currency'] !== $refCurrency ? 'CURRENCY_MISMATCH' : 'BASIS_MISMATCH';
        }
        // An outlier is a plausible typo rather than a bargain: 40%+ below
        // the next cheapest comparable quote.
        $q['outlier'] = false;
    }
    unset($q);

    if ($lowestComparable !== null) {
        $sorted = $usable;
        usort($sorted, fn($a, $b) => $a['quoted_price'] <=> $b['quoted_price']);
        $comparablePrices = [];
        foreach ($sorted as $q) {
            if ($q['currency'] === $refCurrency && $q['price_basis'] === $refBasis) $comparablePrices[] = $q['quoted_price'];
        }
        if (count($comparablePrices) >= 2) {
            $second = $comparablePrices[1];
            if ($comparablePrices[0] > 0 && ($second - $comparablePrices[0]) / $second >= 0.40) {
                foreach ($quotes as &$q) {
                    if (abs($q['quoted_price'] - $comparablePrices[0]) < 0.0001) {
                        $q['outlier'] = true;
                        $q['flags'][] = 'OUTLIER';
                    }
                }
                unset($q);
            }
        }
    }

    $lowRowId = null;
    if ($lowestComparable !== null) {
        foreach ($quotes as &$q) {
            if ($q['comparable'] && abs($q['quoted_price'] - $lowestComparable) < 0.0001) {
                $lowRowId = $q['id'] ?? null;
                break;
            }
        }
        unset($q);
    }

    // A row can pick up the same flag from two different checks (e.g. a
    // quote that is both unranked and out of scope) - show each once.
    foreach ($quotes as &$q) {
        $q['flags'] = array_values(array_unique($q['flags']));
    }
    unset($q);

    return [
        'rows'          => $quotes,
        'low'           => $lowRowId,
        'low_price'     => $lowestComparable,
        'ref_currency'  => $refCurrency,
        'ref_basis'     => $refBasis,
        'currency_mixed'=> count($currencies) > 1,
        'basis_mixed'   => count($basesUsed) > 1,
    ];
}

/** Human wording for a comparison flag, for tooltips and screen-reader text. */
function quote_flag_label(string $flag): string {
    return [
        'ZERO_PRICE'         => 'No price recorded',
        'CURRENCY_MISMATCH'  => 'Quoted in a different currency - not comparable without a rate',
        'BASIS_MISMATCH'     => 'Quoted on a different price basis - not comparable as-is',
        'EXPIRED'            => 'Validity has passed',
        'NO_SOURCE'          => 'No record of how this price was received',
        'OUTLIER'            => 'Far below the other quotes - check for a typo',
    ][$flag] ?? $flag;
}

/**
 * The supplier quote that should drive costing / the customer quotation for
 * one product: the awarded one if staff picked it, otherwise the lowest
 * comparable one, otherwise null. Never guesses across currencies or bases.
 */
function awarded_or_lowest_quote(array $comparison): ?array {
    foreach ($comparison['rows'] as $r) {
        if (!empty($r['is_awarded'])) return $r;
    }
    if (empty($comparison['low'])) return null;
    foreach ($comparison['rows'] as $r) {
        if (($r['id'] ?? null) === $comparison['low']) return $r;
    }
    return null;
}

/**
 * Marks one supplier quote as the one being used, clearing any previous
 * award for the same product. Returns the awarded row id.
 */
function award_supplier_quote(mysqli $mysqli, int $quoteId, int $itemId, bool $awarded): void {
    $mysqli->begin_transaction();
    try {
        if ($awarded) {
            $clear = $mysqli->prepare("UPDATE supplier_quotations SET is_awarded = 0 WHERE inquiry_item_id = ?");
            $clear->bind_param('i', $itemId);
            $clear->execute();
        }
        $set = $mysqli->prepare("UPDATE supplier_quotations SET is_awarded = ? WHERE id = ? AND inquiry_item_id = ?");
        $on = $awarded ? 1 : 0;
        $set->bind_param('iii', $on, $quoteId, $itemId);
        $set->execute();
        $mysqli->commit();
    } catch (mysqli_sql_exception $e) {
        $mysqli->rollback();
        throw $e;
    }
}

/**
 * Recalculates the authorised total of an inquiry already past pricing, from
 * the admin price x quantity of its products. Never changes the status.
 */
/**
 * Saves a new inquiry (status Inquiry Received) with its product lines and
 * returns its id. $d holds the inquiry columns; $items is a list of
 * [name, spec, qty, unit, make, origin]. Validation and permission are the
 * caller's job. Used by the New Inquiry page and the AI assistant.
 */
function create_inquiry_record(mysqli $mysqli, array $d, array $items, int $userId): int {
    $systemRef = generate_system_ref($mysqli);
    $stmt = $mysqli->prepare("INSERT INTO inquiries
        (system_ref_no, original_inquiry_no, inquiry_type, product_category, receiving_date, inquiry_title,
         description, department, tender_reference_no, customer_id, buyer_contact_person, buyer_email, buyer_phone,
         attachment_path, closing_date, currency, status, created_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'Inquiry Received', ?)");
    $f = fn($k, $default = '') => $d[$k] ?? $default;
    $originalNo = $f('original_inquiry_no'); $type = $f('inquiry_type', null); $category = $f('product_category');
    $received = $f('receiving_date', date('Y-m-d')); $title = $f('inquiry_title'); $description = $f('description');
    $department = $f('department'); $ref = $f('tender_reference_no'); $customerId = (int)$f('customer_id', 0);
    $contact = $f('buyer_contact_person'); $email = $f('buyer_email'); $phone = $f('buyer_phone');
    $attachment = $f('attachment_path', null); $closing = $f('closing_date', null); $currency = $f('currency', 'USD');
    $stmt->bind_param(
        'sssssssssissssssi',
        $systemRef, $originalNo, $type, $category, $received, $title,
        $description, $department, $ref, $customerId, $contact, $email, $phone,
        $attachment, $closing, $currency, $userId
    );
    $stmt->execute();
    $newId = (int)$mysqli->insert_id;
    log_status_change($mysqli, $newId, null, 'Inquiry Received', $userId);

    $itemStmt = $mysqli->prepare("INSERT INTO inquiry_items (inquiry_id, item_name, specification, quantity, unit, required_make, required_origin) VALUES (?,?,?,?,?,?,?)");
    foreach ($items as $it) {
        $itemStmt->bind_param('issdsss', $newId, $it['name'], $it['spec'], $it['qty'], $it['unit'], $it['make'], $it['origin']);
        $itemStmt->execute();
    }
    return $newId;
}

/**
 * Whether the logged-in user may edit the product lines of an inquiry: admins
 * always, staff on inquiries assigned to them, and only while it is open.
 * Used by the Items tab and the AI assistant so both follow one rule.
 */
function can_edit_inquiry_items(mysqli $mysqli, array $inquiry): bool {
    if (!is_open_status((string)($inquiry['status'] ?? ''))) return false;
    if (can('inquiry_items_manage')) return true;
    $me = current_user();
    return can('inquiry_items_add') && $me && user_can_access_inquiry($mysqli, (int)$me['id'], (int)$inquiry['id']);
}

/**
 * Saves a product line. $fields holds item_name, specification, quantity,
 * unit, required_make and required_origin. Returns an error message, or null
 * when saved. Permission must be checked by the caller.
 */
function update_inquiry_item(mysqli $mysqli, int $inquiryId, int $itemId, array $fields): ?string {
    $name   = trim((string)($fields['item_name'] ?? ''));
    $qtyRaw = trim((string)($fields['quantity'] ?? ''));
    if ($name === '') return 'Item name is required.';
    if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0) return 'Enter a quantity greater than zero.';
    $spec   = trim((string)($fields['specification'] ?? ''));
    $qty    = (float)$qtyRaw;
    $unit   = trim((string)($fields['unit'] ?? ''));
    $make   = trim((string)($fields['required_make'] ?? ''));
    $origin = trim((string)($fields['required_origin'] ?? ''));
    $upd = $mysqli->prepare("UPDATE inquiry_items SET item_name=?, specification=?, quantity=?, unit=?, required_make=?, required_origin=? WHERE id=? AND inquiry_id=?");
    $upd->bind_param('ssdsssii', $name, $spec, $qty, $unit, $make, $origin, $itemId, $inquiryId);
    $upd->execute();
    // The authorised total is price x quantity, so a new quantity changes it.
    inquiry_refresh_authorized_total($mysqli, $inquiryId);
    return null;
}

/**
 * Removes one product line and everything hanging off it (supplier quotes,
 * RFQ lines, quotation lines and their files), then recomputes the authorised
 * total. Returns false when the item does not belong to this inquiry.
 */
function delete_inquiry_item_record(mysqli $mysqli, int $inquiryId, int $itemId): bool {
    $chk = $mysqli->prepare("SELECT id FROM inquiry_items WHERE id = ? AND inquiry_id = ?");
    $chk->bind_param('ii', $itemId, $inquiryId);
    $chk->execute();
    if (!$chk->get_result()->fetch_assoc()) return false;

    $paths = [];
    $quoteIds = [];
    $qs = $mysqli->prepare("SELECT id, attachment_path, admin_attachment_path FROM supplier_quotations WHERE inquiry_id = ? AND inquiry_item_id = ?");
    $qs->bind_param('ii', $inquiryId, $itemId);
    $qs->execute();
    foreach ($qs->get_result()->fetch_all(MYSQLI_ASSOC) as $q) {
        $quoteIds[] = (int)$q['id'];
        foreach (['attachment_path', 'admin_attachment_path'] as $col) {
            if (!empty($q[$col])) $paths[] = $q[$col];
        }
    }

    $fileDel = $mysqli->prepare("DELETE FROM file_attachments WHERE entity_type IN ('supplier_quote','supplier_quote_admin') AND entity_id = ?");
    $fileSel = $mysqli->prepare("SELECT file_path FROM file_attachments WHERE entity_type IN ('supplier_quote','supplier_quote_admin') AND entity_id = ?");
    foreach ($quoteIds as $qid) {
        $fileSel->bind_param('i', $qid);
        $fileSel->execute();
        foreach ($fileSel->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
            if (!empty($f['file_path'])) $paths[] = $f['file_path'];
        }
        $fileDel->bind_param('i', $qid);
        $fileDel->execute();
    }

    $mysqli->begin_transaction();
    try {
        $del = $mysqli->prepare("DELETE FROM quotation_items WHERE inquiry_item_id = ?");
        $del->bind_param('i', $itemId);
        $del->execute();

        $del = $mysqli->prepare("DELETE FROM rfq_items WHERE inquiry_item_id = ?");
        $del->bind_param('i', $itemId);
        $del->execute();

        $del = $mysqli->prepare("DELETE FROM supplier_quotations WHERE inquiry_id = ? AND inquiry_item_id = ?");
        $del->bind_param('ii', $inquiryId, $itemId);
        $del->execute();

        $del = $mysqli->prepare("DELETE FROM inquiry_items WHERE id = ? AND inquiry_id = ?");
        $del->bind_param('ii', $itemId, $inquiryId);
        $del->execute();

        $mysqli->commit();
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }

    delete_inquiry_files(array_values(array_unique(array_filter($paths))));
    inquiry_refresh_authorized_total($mysqli, $inquiryId);
    return true;
}

function inquiry_refresh_authorized_total(mysqli $mysqli, int $inquiryId): void {
    $inq = $mysqli->query("SELECT status, currency FROM inquiries WHERE id = " . $inquiryId)->fetch_assoc();
    $status = $inq['status'] ?? '';
    if ($status === '' || is_terminal_status($status) || in_array($status, ['Assigned', 'Staff Processing', 'Price Awaiting'], true)) return;

    $st = $mysqli->prepare("SELECT quantity, admin_price, admin_price_currency FROM inquiry_items WHERE inquiry_id = ?");
    $st->bind_param('i', $inquiryId);
    $st->execute();
    $total = 0.0;
    $currencies = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $it) {
        if ($it['admin_price'] === null) continue;
        $total += (float)$it['quantity'] * (float)$it['admin_price'];
        $currencies[$it['admin_price_currency'] ?: ($inq['currency'] ?: 'USD')] = true;
    }
    $authTotal = count($currencies) === 1 ? $total : null;
    $cur = count($currencies) === 1 ? array_key_first($currencies) : ($inq['currency'] ?: 'USD');

    $up = $mysqli->prepare("UPDATE inquiries SET authorized_price = ?, currency = ? WHERE id = ?");
    $up->bind_param('dsi', $authTotal, $cur, $inquiryId);
    $up->execute();
}

/**
 * Makes a product's admin price follow the supplier quote in use (none in use
 * means no price), then brings the inquiry's authorised total into step.
 */
function sync_item_admin_price(mysqli $mysqli, int $itemId): void {
    $st = $mysqli->prepare("SELECT ii.inquiry_id, ii.admin_price, sq.admin_price AS quote_price, sq.admin_price_currency AS quote_currency, sq.admin_message AS quote_message
                              FROM inquiry_items ii
                              LEFT JOIN supplier_quotations sq ON sq.inquiry_item_id = ii.id AND sq.is_awarded = 1
                             WHERE ii.id = ?");
    $st->bind_param('i', $itemId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    if (!$row || ($row['admin_price'] === null && $row['quote_price'] === null)) return;

    $up = $mysqli->prepare("UPDATE inquiry_items SET admin_price = ?, admin_price_currency = ?, admin_message = ? WHERE id = ?");
    $up->bind_param('dssi', $row['quote_price'], $row['quote_currency'], $row['quote_message'], $itemId);
    $up->execute();
    inquiry_refresh_authorized_total($mysqli, (int)$row['inquiry_id']);
}

/**
 * The recorded supplier quotes for every product line of one inquiry, each
 * wrapped in a comparison payload plus the single quote that should drive
 * costing / the customer quotation (awarded, else lowest comparable).
 * Keyed by inquiry_item_id so callers never have to re-derive it.
 */
function inquiry_supplier_quotes(mysqli $mysqli, int $inquiryId): array {
    $out = [];
    $qStmt = $mysqli->prepare(
        "SELECT sq.*, COALESCE(s.name, sq.supplier_name) AS supplier_name, s.supplier_type
         FROM supplier_quotations sq
         LEFT JOIN suppliers s ON s.id = sq.supplier_id
         WHERE sq.inquiry_id = ? AND sq.inquiry_item_id IS NOT NULL
         ORDER BY sq.is_awarded DESC, sq.quoted_price ASC"
    );
    $qStmt->bind_param('i', $inquiryId);
    $qStmt->execute();
    $grouped = [];
    $qResult = $qStmt->get_result();
    while ($q = $qResult->fetch_assoc()) {
        $grouped[(int)$q['inquiry_item_id']][] = $q;
    }
    foreach ($grouped as $itemKey => $rows) {
        $comp = quote_comparison($rows);
        $out[$itemKey] = [
            'comparison' => $comp,
            'chosen'     => awarded_or_lowest_quote($comp),
        ];
    }
    return $out;
}

/* ---------------------------------------------------------------
 * The next step
 * ------------------------------------------------------------- */

/**
 * Works out the single most useful thing to do next on an inquiry, and
 * whether it is actually available to the current user. Every screen shows
 * the same answer, so the "which button do I press" question has one answer
 * instead of ten equally-weighted buttons.
 *
 * Returns null for a closed inquiry.
 */
function inquiry_next_step(mysqli $mysqli, array $inquiry, ?int $userId = null): ?array {
    $status = (string)($inquiry['status'] ?? '');
    if (is_terminal_status($status)) return null;
    if ($status === 'Pending Clarification') {
        return [
            'key'      => 'clarification',
            'label'    => 'Waiting on clarification',
            'detail'   => trim((string)($inquiry['clarification_reason'] ?? '')) ?: 'This inquiry is paused until a clarification is resolved.',
            'cta'      => 'Resume Processing',
            'url'      => null,
            'blocked'  => true,
        ];
    }

    $id      = (int)$inquiry['id'];
    $userId  = $userId ?? (int)(current_user()['id'] ?? 0);
    $isAdmin = can('inquiry_view_all');
    $isMine  = (int)($inquiry['assigned_to'] ?? 0) === $userId;
    $canWork = $isAdmin || $isMine;

    $items = 0;
    $res = $mysqli->prepare("SELECT COUNT(*) c FROM inquiry_items WHERE inquiry_id = ?");
    $res->bind_param('i', $id);
    $res->execute();
    $items = (int)($res->get_result()->fetch_assoc()['c'] ?? 0);

    if ($status === 'Inquiry Received') {
        if (!can('inquiry_assign')) {
            return ['key' => 'assign', 'label' => 'Needs assignment', 'detail' => 'Waiting for an admin to assign this inquiry to a staff member.', 'cta' => null, 'url' => null, 'blocked' => true];
        }
        return ['key' => 'assign', 'label' => 'Assign to a staff member', 'detail' => 'This inquiry has not been assigned yet.', 'cta' => 'Assign', 'url' => APP_URL . '/inquiries/assign.php?id=' . $id, 'blocked' => false];
    }

    if ($status === 'Assigned') {
        if (!$canWork) {
            return ['key' => 'start', 'label' => 'Waiting to start processing', 'detail' => 'Assigned to ' . trim((string)($inquiry['assigned_to_name'] ?? 'a staff member')) . '.', 'cta' => null, 'url' => null, 'blocked' => true];
        }
        if ($items === 0) {
            return ['key' => 'items', 'label' => 'Add the products being quoted', 'detail' => 'Add at least one product line before collecting supplier prices.', 'cta' => 'Add items', 'url' => APP_URL . '/inquiries/view.php?id=' . $id . '#items', 'blocked' => false];
        }
        $sq = inquiry_supplier_quote_stats($mysqli, $id);
        if ($sq['products_quoted'] < $sq['products_total']) {
            $missingItemId = inquiry_first_item_without_quote($mysqli, $id) ?: inquiry_first_item_id($mysqli, $id);
            return ['key' => 'supplier_quotes', 'label' => 'Record supplier quotations', 'detail' => 'Add one or more supplier prices for each product (' . $sq['products_quoted'] . ' of ' . $sq['products_total'] . ' products covered). You can add as many suppliers as you need.', 'cta' => 'Record Supplier Quotations', 'url' => APP_URL . '/supplier_quotes/record.php?inquiry_item_id=' . (int)$missingItemId . '&return_to=inquiry', 'blocked' => false];
        }
    }

    if ($status === 'Staff Processing') {
        if ($items === 0) {
            return ['key' => 'items', 'label' => 'Add the products being quoted', 'detail' => 'There are no product lines on this inquiry yet.', 'cta' => 'Add items', 'url' => APP_URL . '/inquiries/view.php?id=' . $id . '#items', 'blocked' => false];
        }
        $sq = inquiry_supplier_quote_stats($mysqli, $id);
        if ($sq['products_quoted'] < $sq['products_total']) {
            $missingItemId = inquiry_first_item_without_quote($mysqli, $id) ?: inquiry_first_item_id($mysqli, $id);
            return ['key' => 'supplier_quotes', 'label' => 'Record supplier quotations', 'detail' => 'Add at least one supplier price for every product (' . $sq['products_quoted'] . ' of ' . $sq['products_total'] . ' covered). No RFQ is needed.', 'cta' => 'Record Supplier Quotations', 'url' => APP_URL . '/supplier_quotes/record.php?inquiry_item_id=' . (int)$missingItemId . '&return_to=inquiry', 'blocked' => false];
        }
    }

    if (in_array($status, ['Assigned', 'Staff Processing', 'Price Awaiting'], true)) {
        if (!can('inquiry_pricing')) {
            return ['key' => 'pricing', 'label' => 'Waiting for pricing authorisation', 'detail' => 'Supplier quotations are recorded. An admin now sets the price for each product.', 'cta' => null, 'url' => null, 'blocked' => true];
        }
        return ['key' => 'pricing', 'label' => 'Set a price for each product', 'detail' => 'In the Supplier Quotes tab, click Use on the supplier you choose for each product and enter the price. As soon as a price is set, the inquiry moves to Offer Submission.', 'cta' => 'Set Product Prices', 'url' => '#supplier-quotes', 'blocked' => false];
    }

    if ($status === 'Priced') {
        $qres = $mysqli->prepare("SELECT COUNT(*) c FROM customer_quotations WHERE inquiry_id = ?");
        $qres->bind_param('i', $id);
        $qres->execute();
        $hasQuote = (int)($qres->get_result()->fetch_assoc()['c'] ?? 0) > 0;
        if (!$hasQuote) {
            return ['key' => 'quotation', 'label' => 'Prepare the customer quotation', 'detail' => 'Price authorised' . (isset($inquiry['authorized_price']) && $inquiry['authorized_price'] !== null
                ? ' at ' . ($inquiry['currency'] ?: 'USD') . ' ' . money($inquiry['authorized_price'])
                : '') . '. Build the quotation line by line, or upload the ready-made customer quotation PDF.', 'cta' => 'Create Quotation', 'url' => APP_URL . '/quotations/create.php?inquiry_id=' . $id, 'blocked' => false];
        }
        $lq = $mysqli->prepare("SELECT id FROM customer_quotations WHERE inquiry_id = ? ORDER BY id DESC LIMIT 1");
        $lq->bind_param('i', $id);
        $lq->execute();
        $latestQuoteId = (int)($lq->get_result()->fetch_assoc()['id'] ?? 0);
        return ['key' => 'dispatch', 'label' => 'Dispatch the quotation', 'detail' => 'Open the quotation, enter the courier tracking number and click Mark Dispatched - that completes the inquiry.', 'cta' => 'Open Quotation & Dispatch', 'url' => APP_URL . '/quotations/view.php?id=' . $latestQuoteId, 'blocked' => false];
    }

    if ($status === 'Offer Submitted') {
        return ['key' => 'tracking', 'label' => 'Close the inquiry', 'detail' => 'Open More, record the courier tracking and click Mark Completed.', 'cta' => null, 'url' => null, 'blocked' => false];
    }

    return null;
}

/* ---------------------------------------------------------------
 * Guard helpers used by the pages
 * ------------------------------------------------------------- */

/** True when at least one customer quotation exists for the inquiry. */
function inquiry_has_customer_quotation(mysqli $mysqli, int $inquiryId): bool {
    $stmt = $mysqli->prepare("SELECT COUNT(*) c FROM customer_quotations WHERE inquiry_id = ?");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    return (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0) > 0;
}

/**
 * Supplier-quote coverage for one inquiry: total quotes, how many products
 * have at least one price, and how many quotes staff have marked for use.
 */
function inquiry_supplier_quote_stats(mysqli $mysqli, int $inquiryId): array {
    $stmt = $mysqli->prepare(
        "SELECT COUNT(*) AS quotes,
                COUNT(DISTINCT inquiry_item_id) AS products_quoted,
                COALESCE(SUM(CASE WHEN is_awarded = 1 THEN 1 ELSE 0 END), 0) AS awarded
           FROM supplier_quotations
          WHERE inquiry_id = ?"
    );
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: [];

    $totalStmt = $mysqli->prepare("SELECT COUNT(*) c FROM inquiry_items WHERE inquiry_id = ?");
    $totalStmt->bind_param('i', $inquiryId);
    $totalStmt->execute();
    $productsTotal = (int)($totalStmt->get_result()->fetch_assoc()['c'] ?? 0);

    return [
        'quotes'          => (int)($row['quotes'] ?? 0),
        'products_total'  => $productsTotal,
        'products_quoted' => (int)($row['products_quoted'] ?? 0),
        'awarded'         => (int)($row['awarded'] ?? 0),
    ];
}

/** First product line on an inquiry, used to deep-link the quote form. */
function inquiry_first_item_id(mysqli $mysqli, int $inquiryId): ?int {
    $stmt = $mysqli->prepare("SELECT id FROM inquiry_items WHERE inquiry_id = ? ORDER BY id ASC LIMIT 1");
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int)$row['id'] : null;
}

/** First product that still has no supplier quote, for the next-step link. */
function inquiry_first_item_without_quote(mysqli $mysqli, int $inquiryId): ?int {
    $stmt = $mysqli->prepare(
        "SELECT ii.id
           FROM inquiry_items ii
          WHERE ii.inquiry_id = ?
            AND NOT EXISTS (SELECT 1 FROM supplier_quotations sq WHERE sq.inquiry_item_id = ii.id)
          ORDER BY ii.id ASC LIMIT 1"
    );
    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int)$row['id'] : null;
}

/**
 * Blocks creating a customer quotation before an admin has authorised the
 * selling price. Supplier quotes may be collected from Assigned onwards, but
 * the customer-facing price is only released at Priced (or later).
 * Returns an error string, or null when it is allowed.
 */
function quotation_blocker(mysqli $mysqli, array $inquiry): ?string {
    $status = (string)($inquiry['status'] ?? '');
    if (is_terminal_status($status)) {
        return 'This inquiry is ' . strtolower($status) . ' and cannot be quoted.';
    }
    $authorized = $inquiry['authorized_price'] ?? null;
    if ($authorized === null && $status !== 'Priced') {
        return 'The selling price has not been authorised yet. Record supplier quotations, mark the work complete, and wait for an admin to authorise pricing before preparing the customer quotation.';
    }
    return null;
}

/**
 * Warns when a quotation total breaches the admin-authorised price. Not a
 * hard block - going over budget is sometimes deliberate - but it must never
 * happen silently.
 * Returns a warning string, or null.
 */
function authorised_price_warning(array $inquiry, float $total, string $currency): ?string {
    $authorized = $inquiry['authorized_price'] ?? null;
    if ($authorized === null || $authorized === '') return null;
    $authCur = (string)($inquiry['currency'] ?: 'USD');
    if (strtoupper($currency) !== strtoupper($authCur)) {
        return 'This quotation is in ' . strtoupper($currency) . ' but the authorised price is in ' . $authCur . '. The figures below cannot be compared until one is converted.';
    }
    $delta = $total - (float)$authorized;
    if ($delta > 0.005) {
        return 'Total is ' . money($delta) . ' ' . strtoupper($currency) . ' above the authorised price of ' . money($authorized) . ' ' . strtoupper($currency) . '. Get the authorised price raised before sending.';
    }
    return null;
}

/**
 * True when an RFQ is past its due date and still open, so the list and the
 * inquiry page can say "overdue" instead of making staff work it out.
 */
function rfq_is_overdue(?string $dueDate, string $status): bool {
    if (!$dueDate) return false;
    if (in_array($status, ['Quote Received', 'Expired', 'Void'], true)) return false;
    return strtotime($dueDate) < strtotime(date('Y-m-d'));
}

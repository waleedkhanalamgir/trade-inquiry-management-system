<?php
/**
 * Shared logic for the Employee-wise report (reports/index.php) and the
 * per-employee progress page (reports/employee.php), so both count the same way.
 *
 * Counting rules:
 *  - An inquiry belongs to an employee when they are assigned to it
 *    (inquiry_assignments, or the legacy inquiries.assigned_to column).
 *  - The period filter uses the date the employee was ASSIGNED the inquiry,
 *    not the date the inquiry was created.
 *  - Status groups:
 *      In progress  = Inquiry Received, Assigned, Staff Processing, Pending Clarification
 *      Priced       = Price Awaiting, Priced, Offer Submitted  (staff work done)
 *      Completed    = Completed
 *      Closed (lost)= Cancelled, Not Completed by user
 *  - Progress % = (Completed + Priced) / Total Assigned
 */

/** Every (employee, inquiry, assigned_at) pair, de-duplicated. */
function emp_pairs_sql(): string {
    return "(SELECT ia.user_id, ia.inquiry_id, ia.assigned_at
               FROM inquiry_assignments ia
             UNION
             SELECT i2.assigned_to AS user_id, i2.id AS inquiry_id, COALESCE(i2.assigned_date, i2.created_at) AS assigned_at
               FROM inquiries i2
              WHERE i2.assigned_to IS NOT NULL AND i2.assigned_to <> 0
                AND NOT EXISTS (SELECT 1 FROM inquiry_assignments x
                                 WHERE x.inquiry_id = i2.id AND x.user_id = i2.assigned_to))";
}

function emp_in_progress_statuses(): array { return ['Inquiry Received', 'Assigned', 'Staff Processing', 'Pending Clarification']; }
function emp_priced_statuses(): array      { return ['Price Awaiting', 'Priced', 'Offer Submitted']; }
function emp_lost_statuses(): array        { return ['Cancelled', 'Not Completed by user']; }

function emp_sql_list(array $values): string {
    return "'" . implode("','", $values) . "'";
}

/** SELECT columns that count one employee's inquiries by status group. Expects aliases p (pairs) and i (inquiries). */
function emp_count_columns(): string {
    $prog = emp_sql_list(emp_in_progress_statuses());
    $priced = emp_sql_list(emp_priced_statuses());
    $lost = emp_sql_list(emp_lost_statuses());
    return "COUNT(i.id) AS assigned,
            COALESCE(SUM(i.status IN ($prog)), 0)   AS in_progress,
            COALESCE(SUM(i.status IN ($priced)), 0) AS priced,
            COALESCE(SUM(i.status = 'Completed'), 0) AS completed,
            COALESCE(SUM(i.status IN ($lost)), 0)   AS lost,
            COALESCE(SUM(i.status = 'Cancelled'), 0) AS cancelled,
            COALESCE(SUM(i.status = 'Not Completed by user'), 0) AS not_completed,
            COALESCE(SUM(i.completion_result = 'Technically Accepted'), 0) AS tech_accepted,
            COALESCE(SUM(i.completion_result = 'Technically Rejected'), 0) AS tech_rejected,
            COALESCE(SUM(i.status NOT IN ('Completed', $lost)
                         AND i.closing_date IS NOT NULL AND i.closing_date < NOW()), 0) AS overdue";
}

/** Progress % for a counts row, or null when there is nothing to measure. */
function emp_progress(array $r): ?float {
    $base = (int)$r['assigned'];
    if ($base <= 0) return null;
    return round(((int)$r['completed'] + (int)$r['priced']) / $base * 100, 1);
}

/** Builds "AND col >= ? AND col <= ?" for the period, adding params by reference. */
function emp_period_where(string $col, string $from, string $to, string &$types, array &$params): string {
    $w = '';
    if ($from !== '') { $w .= " AND $col >= ?"; $types .= 's'; $params[] = $from . ' 00:00:00'; }
    if ($to !== '')   { $w .= " AND $col <= ?"; $types .= 's'; $params[] = $to . ' 23:59:59'; }
    return $w;
}

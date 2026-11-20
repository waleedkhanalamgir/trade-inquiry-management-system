<?php
$pageTitle = 'Workflow Guide';
require_once __DIR__ . '/includes/header.php';

$who = [
    'staff' => ['staff', 'staff', 'staff', 'staff', 'staff', 'staff', 'staff'],
];
$role = current_user()['user_role'] ?? 'admin';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Workflow Guide</h1>
        <p class="page-subtitle">How an inquiry moves from start to finish, and what you do at every step.</p>
    </div>
</div>

<div class="alert alert-success" style="margin-bottom:16px;">
    <strong>How to read this guide:</strong> every inquiry in the system follows the same path. The coloured
    bar at the top of an inquiry shows where it is (the pills ahead of it are grey). A blue
    <span class="btn btn-primary btn-sm" style="cursor:default;">Next step</span> card tells the assigned person
    exactly what to do now. Below is the same journey, step by step.
</div>

<?php
$stages = [
    [
        'no'     => 1,
        'name'   => 'Inquiry Received',
        'pill'   => 'status-inquiry-received',
        'who'    => 'Admin',
        'what'   => 'A customer request has come in and been logged in the system.',
        'doing'  => 'The admin registers the inquiry (customer, products, quantities). Until it is given to a staff member nobody can work on it.',
        'steps'  => [
            'Admins only - create the inquiry from the Inquiries menu.',
            'Enter the customer&rsquo;s manual reference number if they have one; otherwise leave it blank and the system generates the reference.',
            'Admin opens the inquiry and adds the product lines under the Items tab.',
            'Admin clicks Assign to Employee, picks the staff member and clicks Assign &amp; Notify.',
        ],
    ],
    [
        'no'     => 2,
        'name'   => 'Assigned',
        'pill'   => 'status-assigned',
        'who'    => 'Staff + Admin',
        'what'   => 'The inquiry now belongs to a specific staff member. Staff only see inquiries assigned to them; admins see everything.',
        'doing'  => 'The assigned person clicks Staff Processing to show they have started. Recording the first supplier quotation also moves the inquiry to Staff Processing automatically.',
        'steps'  => [
            'Open the inquiry, go to the Supplier Quotes tab and click Add Supplier Quote.',
        ],
    ],
    [
        'no'     => 3,
        'name'   => 'Staff Processing',
        'pill'   => 'status-staff-processing',
        'who'    => 'Staff + Admin',
        'what'   => 'Supplier prices are collected for every product, then the admin sets the price for each product.',
        'doing'  => 'Staff record the supplier quotations; the admin picks a supplier per product and sets its price.',
        'steps'  => [
            'Staff: on Add Supplier Quote, type the supplier name, then add one row per product (Product, Unit Price, Unit, Currency). Use + Add Item for more products; choose &ldquo;+ New item&rdquo; for a product that is not on the inquiry yet. Add an attachment, note or technical note and click Save Quotation.',
            'Repeat for every supplier. The Supplier Quotes tab lists each supplier with all of its products.',
            'Admin: on the chosen supplier&rsquo;s row click Use, enter the Price and an optional Message for staff, then Confirm Use. The price is saved on that supplier only.',
            'As soon as the admin sets an authorised price, the inquiry moves to Offer Submission automatically.',
        ],
    ],
    [
        'no'     => 4,
        'name'   => 'Priced',
        'pill'   => 'status-priced',
        'who'    => 'Staff + Admin',
        'what'   => 'Every product has an authorised price. Now the customer quotation is prepared and dispatched.',
        'doing'  => 'Create the quotation, then dispatch it with the courier tracking number.',
        'steps'  => [
            'Open the inquiry and click Offer Submission. The authorised price of each product is shown at the top (with the admin&rsquo;s message).',
            'Build the quotation line by line (unit prices are pre-filled from the authorised prices) or upload the ready-made quotation PDF, then save.',
            'Open the quotation, enter the Courier Tracking Number and click Mark Dispatched.',
        ],
    ],
    [
        'no'     => 5,
        'name'   => 'Completed',
        'pill'   => 'status-completed',
        'who'    => 'All users (read only)',
        'what'   => 'Mark Dispatched closes the inquiry automatically. It drops out of the priority list and no longer shows a red deadline.',
        'doing'  => 'If it needs to come back (customer reopens the case, duplicate, wrong close), an admin can reopen it.',
        'steps'  => [
            'Admins only - click Reopen Inquiry to return a completed (or cancelled) inquiry to Assigned and work it again.',
        ],
    ],
];
?>
?>

<?php foreach ($stages as $st): ?>
<div class="card" style="padding:16px 20px; margin-bottom:14px;">
    <div style="margin-bottom:8px;">
        <span class="d-label" style="margin-right:8px;">Step <?= $st['no'] ?></span>
        <span class="status-pill <?= $st['pill'] ?>"><?= htmlspecialchars($st['name']) ?></span>
        <span class="status-pill status-pending-clarification" style="margin-left:6px; font-size:0.7rem;"><?= htmlspecialchars($st['who']) ?></span>
    </div>
    <p style="margin:0 0 8px 0;"><strong>What happens:</strong> <?= htmlspecialchars($st['what']) ?></p>
    <p style="margin:0 0 10px 0; color:#64748b;"><?= htmlspecialchars($st['doing']) ?></p>
    <ol style="margin:0; padding-left:22px; line-height:1.7;">
        <?php foreach ($st['steps'] as $s): ?>
        <li><?= $s ?></li>
        <?php endforeach; ?>
    </ol>
</div>
<?php endforeach; ?>

<div class="card" style="padding:16px 20px; margin-bottom:14px;">
    <h2 style="margin:0 0 10px 0; font-size:1.05rem;">Special states</h2>
    <table class="table">
        <thead>
            <tr><th>State</th><th>What it means</th><th>What to do</th></tr>
        </thead>
        <tbody>
            <tr>
                <td><span class="status-pill status-pending-clarification">Pending Clarification</span></td>
                <td>The case is paused while something is sorted out (missing specs, unclear prices, waiting on the customer). A reason is recorded in the messages.</td>
                <td>An admin resolves it with the customer, then clicks Resume Processing. The inquiry resumes processing.</td>
            </tr>
            <tr>
                <td><span class="status-pill status-cancelled">Cancelled</span></td>
                <td>The inquiry was stopped (for example the customer withdrew the request). A reason is recorded. Everything becomes read-only.</td>
                <td>An admin can click Reopen Inquiry if it was cancelled by mistake - it returns to Assigned.</td>
            </tr>
            <tr>
                <td><span class="status-pill status-draft">Draft</span></td>
                <td>A work-in-progress customer quotation that has been saved but not yet sent.</td>
                <td>Open it from the Quotations list to keep working, then enter the tracking number and click Mark Dispatched.</td>
            </tr>
        </tbody>
    </table>
</div>

<div class="card" style="padding:16px 20px; margin-bottom:14px;">
    <h2 style="margin:0 0 10px 0; font-size:1.05rem;">Who can do what</h2>
    <table class="table">
        <thead>
            <tr><th>Action</th><th>Staff</th><th>Admin</th></tr>
        </thead>
        <tbody>
            <tr><td>Create an inquiry</td><td></td><td>Yes</td></tr>
            <tr><td>Assign an inquiry to a staff member</td><td></td><td>Yes</td></tr>
            <tr><td>Add / remove product lines</td><td></td><td>Yes</td></tr>
            <tr><td>Start processing and record supplier quotations</td><td>Yes</td><td>Yes</td></tr>
            <tr><td>Build the costing</td><td>Yes</td><td>Yes</td></tr>
<tr><td>Prepare the customer quotation after price approval</td><td>Yes</td><td>Yes</td></tr>
<tr><td>Record courier tracking and mark an inquiry Completed</td><td>Yes</td><td>Yes</td></tr>
<tr><td>Authorize the selling price</td><td></td><td>Yes</td></tr>
            <tr><td>Cancel, reopen, or set Pending Clarification</td><td></td><td>Yes</td></tr>
            <tr><td>Permanently delete an inquiry and its linked records</td><td></td><td>Yes</td></tr>
            <tr><td>Manage customers (client names are admin-only)</td><td></td><td>Yes</td></tr>
            <tr><td>Manage suppliers and items</td><td>Yes</td><td>Yes</td></tr>
            <tr><td>Edit your own name/email and password (My Account)</td><td>Yes</td><td>Yes</td></tr>
        </tbody>
    </table>
</div>

<div class="card" style="padding:16px 20px;">
    <h2 style="margin:0 0 10px 0; font-size:1.05rem;">Where things live</h2>
    <ul style="margin:0; padding-left:20px; line-height:1.9;">
        <li><strong>Inquiries</strong> - every customer request, its items, supplier quotes, quotations, costing, messages and history. This is where you do almost all of the work.</li>
        <li><strong>Supplier Quotes</strong> - manually recorded supplier prices per product, opened from the Supplier Quotes tab on an inquiry.</li>
        <li><strong>Quotations</strong> - documents sent to the customer, and their status (Draft, Sent, Dispatched).</li>
        <li><strong>Costing</strong> - the landed-cost build-up (unit rate, duties, freight, clearing, margin factor) behind each inquiry.</li>
        <li><strong>Suppliers / Items</strong> - the master lists used everywhere else. Customers (client identities) are managed by admins only.</li>
        <li><strong>Reports</strong> - summaries for management. Dashboard - your personal start page.</li>
    </ul>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
# Trade IMS — Inquiry & Sales Management System (PHP + MySQL)

A trading company's IMS: manages the full inquiry-to-order pipeline
(Inquiry Received → Assigned → Staff Processing → Price Awaiting →
Priced → Offer Submitted → Completed), master data
(customers/suppliers/items), costing, tenders, courier-based quotation
dispatch, order conversion, and reporting — with 2 roles (admin/staff)
and row-level access control.

## Requirements
- PHP 8.0+ with `mysqli` extension
- MySQL / MariaDB
- A web server (Apache/Nginx) or PHP's built-in server for local testing

## Setup

1. **Create the database (fresh install)**
   ```bash
   mysql -u root -p < sql/schema.sql
   ```
   This creates the `ims_db` database, all tables, and seed data
   (notification templates, sample customers/suppliers/items).
   Two demo users are seeded (see the bottom of `sql/schema.sql`);
   every account's default password is `admin123` — change them on
   first login.

2. **Upgrading an existing installation**
   ```bash
   mysql -u root -p < sql/migration_from_v1.sql          # only for the old v1 build
   mysql -u root -p ims_db < sql/migration_to_client_flow.sql   # always
   ```
   `migration_to_client_flow.sql` idempotently adds the client-flow
   columns/constraints, maps the old statuses on to the new workflow
   (New→Inquiry Received, Under Review→Assigned, RFQ Sent/Quotation
   Received→Staff Processing, Quoted→Priced, Negotiation→Offer Submitted,
   Won→Completed, Lost→Cancelled), and seeds the new notification templates.

3. **Configure the connection**
   Copy `config/db.example.php` to `config/db.php`, then set `DB_HOST`,
   `DB_USER`, `DB_PASS`, `DB_NAME`, and `BASE_URL_DEFAULT` (the base URL where
   you're serving this folder, no trailing slash). `config/db.php` is ignored
   by Git so real credentials are never committed. For the AI assistant, copy
   `config/ai.example.php` to `config/ai.php` and add your API key; without a
   key the chat button stays hidden.

4. **Run it**
   - With PHP's built-in server (from inside the `ims/` folder):
     ```bash
     php -S localhost:8000
     ```
     Set `APP_URL` to `http://localhost:8000` and visit that URL.
   - Or point an Apache/Nginx vhost's document root at this folder.

5. **Make `uploads/attachments` and `uploads/slips` writable** by the web
   server user (`chmod 775` or adjust ownership as needed). These files are
   served only through `download.php` (authenticated, and access-checked
   against the inquiry), never directly.

6. **Schedule the reminder engine** (closing-date reminders at ~3 days,
   ~2 days, and the 48-hour critical point):
   ```
   */30 * * * * php /path/to/ims/cron/send_reminders.php >> /path/to/ims/cron/reminders.log 2>&1
   ```

## Roles & permissions

Two roles: `admin` and `staff`.

The central permission map lives in `includes/auth.php` → `PERMISSIONS()`.
Every module gates on `can($perm)` / `require_can($perm)`, so changing a
role's access is a one-line change there. Staff have every operational
module (inquiries, suppliers, items, quotations, costing,
tenders, orders, reports); they only see and act on their own
**assigned** inquiries (see `inquiry_scope()` / `user_can_access_inquiry()`).
Admins additionally see everything, and only admins manage pricing
authorization, assignments, cancellations, users and settings.

### Staff restrictions (client rules)

| Permission | Who | What it hides/blocks |
|---|---|---|
| `inquiry_pool_view` | admin | staff never see a general pool - only the inquiries assigned to them |
| `inquiry_buyer_details` | admin | buyer contact name / email / phone on the inquiry forms and inquiry screen |
| `inquiry_receiving_date` | admin | the original inquiry receiving date (form, list, customer record) |
| `inquiry_sub_assign` | admin | staff can never hand an inquiry to another user; only an admin assigns or re-assigns |
| `customer_identity` | admin | the customer / client name on every screen (inquiry list/detail, dashboard, quotations, orders, costing, reports) |
| `inquiry_delete` | admin | the Delete Inquiry action (permanently removes the inquiry and every linked record/file) |
| `customers_view` / `customers_manage` | admin | the whole Customers module (client master data) |
| `customers_delete` | admin | the Delete Customer action (linked inquiries/orders are kept and unlinked) |

Staff may not change the buyer details, the customer or the receiving
date either: the values posted by a staff member are discarded and the
stored ones kept.

Every user can edit their own name/email and change their own password from
**My Account** in the profile menu (`account.php`); password changes require
the current password. Admins can still manage any account from `users/manage.php`.

## Module map

| Module | Location | Notes |
|---|---|---|
| Dashboard | `dashboard.php` | KPI cards, status breakdown, closing-soon, follow-ups, clarification queue |
| Inquiries | `inquiries/` | client-flow statuses, dynamic items, notes/follow-ups, clarification requests, working-hours tracking |
| Customers | `customers/` | master data with inquiry/order counts |
| Suppliers | `suppliers/` | master data |
| Items | `items/` | item master used by inquiries |
| Supplier Quotes | `supplier_quotes/` | manual supplier quotations per product, with supplier name, edit/delete and selected quote; the inquiry tab lists recorded quotes per product, filters by product and provides Use/Clear |
| Quotations | `quotations/` | customer quotations prepared after price authorisation, revisions, courier dispatch (tracking no. + slip) |
| Costing | `costing/` | EXW/FOB/CIF cost build-up, margin, selling price |
| Tenders | `tenders/` | tender register with submission status |
| Orders | `orders/` | converts Completed inquiries into orders |
| Reports | `reports/` | per-period summary + CSV export (Completed/Cancelled, closed value) |
| Users | `users/manage.php` | admin/staff management |
| Notifications | `notifications/manage.php`, `notifications.php` | template editor + in-app inbox |
| File serving | `download.php` | authenticated, access-checked downloads for attachments/slips |

## Inquiry workflow

| Stage | Who acts | Where it happens |
|---|---|---|
| Inquiry Received | staff | `inquiries/create.php` |
| Assigned | admin | `inquiries/assign.php` |
| Staff Processing | staff (assigned) | `supplier_quotes/record.php` — select an inquiry product, then record a supplier quotation with unit price, unit, currency, optional attachment, note and technical note; use Save & Add Another Item to keep the supplier and price more products. In `inquiries/view.php` → Supplier Quotes, filter by product, edit/delete quotes, and Use/Clear the selected quote. |
| Price Awaiting | staff | `inquiries/view.php` — complete work (requires at least one supplier quotation; records technical compliance and work-completed timestamp) |
| Priced | admin | `inquiries/view.php` — authorize the price (records authorized price/currency) |
| Offer Submitted | staff | `inquiries/view.php` or `quotations/view.php` dispatch — courier, tracking no., slip |
| Completed | staff | `inquiries/view.php` — requires tracking number; records completion date + working hours (Mon–Fri 09:00–17:30, Sat 09:00–13:30) |
| Cancelled | admin | `inquiries/view.php` (reason required) |
| Pending Clarification | admin → staff | `inquiries/view.php` — clarify request, then resume |

Completed inquiries become eligible for conversion into orders
(`orders/create.php`).

Helpers shared across modules are in `includes/functions.php`
(`generate_ref`, `inquiry_statuses`, `inquiry_scope`, `is_terminal_status`,
`set_inquiry_status`, `upload_file`, `remaining_time`,
`user_can_access_inquiry`, `notify_roles`, `deadline_status`, `money`, …).

## Notes / pre-production checklist
- Email uses SMTP via `includes/mailer.php`; be sure to fill in real SMTP
  settings in `config/db.php` (or `includes/mailer.php`) before going live.
- File uploads are stored on local disk and streamed through `download.php`; move
  to cloud storage if you deploy across servers.
- Add HTTPS and rate limiting on `login.php` before production.
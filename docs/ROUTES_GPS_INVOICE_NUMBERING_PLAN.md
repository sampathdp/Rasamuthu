# Route Management, GPS Monitoring and Offline Invoice Numbering — Implementation Plan

Status: Phase A security fixes implemented. Offline invoice numbering is **blocked by the business
decisions in section 5**. Phases B–D are planned and not started.

Customer GPS coordinates were out of scope when this plan was written. Since then the mobile app
saves a shop's position while billing, and saved positions are shown on a customer map (web:
`/customers/map`; app: Customers, map button). A location picker and geocoding are still not planned.

---

## 1. What exists today (inspected)

| Area | Existing implementation | Reuse |
|---|---|---|
| Routes | `sales_routes` (code, name, description, branch, is_active). No ulid, no rep/vehicle/day columns. Read-only lookup `GET /master-data/lookups/sales-routes`. | Extend the table; no new route table. |
| Customer → route | `customers.sales_route_id` (one route, no history, no sequence). Customer list can filter by route. | Keep as the "current route" pointer; add an assignment history table beside it. |
| Representatives | `sales_representatives` (linked `user_id`), CRUD under `master-data/sales-representatives`. | Reuse. |
| Vehicles | `vehicles` + `vehicle_assignments` (vehicle, rep, optional route, from/to). CRUD + assign/unassign. | Reuse `vehicle_assignments` for vehicle↔rep; route schedules reference vehicles. |
| Devices | `mobile_devices`, `device_assignments` (device ↔ rep, from/to), approval flow. | Ownership checks for number blocks. |
| Sessions | `daily_sales_sessions` (rep, vehicle, route, date). | Planned vs actual route per day. |
| GPS | `gps_locations` (device, rep, vehicle, session, point id, lat/lng, accuracy, speed, heading, recorded_at). `GpsPointsSyncHandler` ingests via `POST /mobile/sync`. One read endpoint `GET /gps/route-history` (rep + date, `gps.view`). Mobile default interval ≈ 60 s; points stored locally then uploaded — **not real-time**. | Add latest-location / status / filtered history endpoints only. No mobile tracking change. |
| Invoice numbers | `DocumentNumberService` — `document_sequences` row locked `FOR UPDATE`, format `INV-YYYY-NNNNNN`; `sales_invoices.invoice_number` UNIQUE. | Number blocks are carved from this same sequence (recommended option, §5). |
| Mobile invoices | Outbox in SQLite; **the app never creates an invoice number**. An offline invoice has no number until `POST /mobile/sync` creates and posts it, and the server assigns the number then. Idempotency via `client_transaction_id` = `sales_invoices.client_reference`. | Keep outbox and idempotency; add reserved number to the payload. |
| Printing | **No printing exists in the mobile app.** Invoice detail offers "copy as text" of a server (synced) invoice only. | A print/receipt path must be built (printer hardware decision, §5). |

### Answer to "two reps bill offline, two customers get the same number"

With the code as it is today this **cannot** happen: offline invoices carry no number, and the
server numbers them one at a time under a row lock at sync, with a UNIQUE index as backstop. The
real gap is the opposite: the customer cannot be handed an official numbered invoice while the rep
is offline. Giving them one safely needs the server-reserved number blocks below. A number that the
phone makes up by itself (for example, "last number + 1") must never be used, because two phones
would produce the same value.

## 2. Phase A — security fixes (DONE, see §7 for test results)

1. **Invoice IDOR.** `SalesInvoiceController` `show`, `post`, `cancel`, `reverse` now apply the same
   row scope as the list (`InvoiceVisibility`): without `sales.invoices.view_all` a user only reaches
   invoices of their own linked representative; out-of-scope ids answer 404.
2. **Cost fields.** New permission `inventory.costs.view` (`CostVisibility`). Without it these fields
   are omitted server-side: `products.standard_cost`; inventory balances `average_unit_cost`,
   `total_value`; movements `unit_cost`, `total_cost`; stock adjustment `total_value` and line costs;
   stock transfer line costs. Migration `2026_12_13_000100` grants it to every existing role that
   can read products/inventory **except** `sales_representative`, so only reps lose access.

Further findings (not fixed, need a permission decision): `GET collections/receipts/{id}` and
`GET expenses/{id}` have no row scope either; a representative holding `collections.receipts.view`
/ `expenses.view` can read another rep's receipt/expense by id. Proposed fix: same pattern with
`collections.receipts.view_all` / `expenses.view_all`.

## 3. Offline invoice number reservation — proposed design

### 3.1 Data

`invoice_number_blocks`
- `ulid`, `document_type` (`sales_invoice`), `branch_id`, `year`, `prefix`,
  `start_number`, `end_number` (integers in the shared sequence), `block_size`
- `mobile_device_id`, `sales_representative_id` (both required)
- `status`: `active` | `exhausted` | `revoked` | `expired`; `expires_at` (nullable)
- `allocated_by`, `allocated_at`, `revoked_by`, `revoked_at`, `revocation_reason`
- CHECK `end_number >= start_number`; UNIQUE (`document_type`, `branch_id`, `year`, `start_number`)

`reserved_invoice_numbers` (one row per number, written when the block is allocated)
- `invoice_number_block_id`, `sequence_number`, `invoice_number` **UNIQUE**
- `status`: `available` | `used` | `voided` | `flagged`
- `sales_invoice_id` (UNIQUE, nullable), `client_transaction_id` (nullable), `used_at`
- `voided_at`, `voided_by`, `void_reason`
- Rows are never deleted.

Security events (wrong device, number outside block, revoked block, reuse attempt) go to the
existing `audit_logs` through `AuditLogger`.

### 3.2 Allocation (server, online)

`POST /api/v1/mobile/invoice-number-blocks` (`mobile.sync`, registered + approved device, device
currently assigned to the caller's representative):

1. Transaction. Lock the `document_sequences` row for `sales_invoice` / year / branch
   (`DocumentNumberService` gets a `reserveBlock(type, date, branch, size)` method).
2. `start = next_number`; `next_number += size`. Web invoices continue after the block.
3. Insert the block and its `size` number rows. Commit.
4. Refuse if the device already holds more than N unused numbers (configurable, prevents hoarding).

Concurrency: the sequence row lock serialises allocations, and the UNIQUE indexes on
`invoice_number` (both tables) are the final guarantee. Example (block size 200):

| Request | Device / Rep | Block |
|---|---|---|
| 1 | DEV-A / REP001 | INV-2026-000101 … INV-2026-000300 |
| web invoice | — | INV-2026-000301 |
| 2 | DEV-B / REP002 | INV-2026-000302 … INV-2026-000501 |

### 3.3 Mobile (offline)

- SQLite tables `number_blocks` and `number_usage`. Block data is written only from a server
  response.
- Creating an invoice: **one SQLite transaction** picks the lowest unused number of an active
  block, marks it consumed with the outbox `client_transaction_id`, inserts the outbox row with the
  number in its payload. Crash/restart safe: either both rows exist or neither.
- Print uses the stored number; reprint reads the same row. No number available → the app refuses
  to create an official invoice and says so. Warning when fewer than a configurable count remain.
- When online, top up automatically before the warning threshold.

### 3.4 Sync (server)

`sales_invoice` payload gains `invoice_number` (required once the feature is on). The handler:

1. Already-processed `client_transaction_id` → return the original result (existing idempotency).
2. Lock the `reserved_invoice_numbers` row `FOR UPDATE`.
3. Reject + audit if: number unknown; block not owned by this device **and** rep; block revoked;
   number `used` by a different invoice; number `voided`.
4. `SalesInvoiceService::createDraft` accepts the pre-assigned number instead of calling
   `DocumentNumberService::next`; posting/accounting/stock unchanged.
5. Mark the number `used` with the invoice id in the same transaction.

### 3.5 Voids, audit, ERP screens

Voiding is an explicit action (mobile "void unused number" queued through sync, or ERP admin) with
a reason; voided numbers are never reused. ERP screens: block allocation list (by device / rep,
used / unused / voided counts), per-number usage history, revoke block, void number.

### 3.6 Existing pending offline invoices

Today's pending outbox entries have no number and were never printed with one. They keep syncing
through the current path (server assigns the number). Payloads without `invoice_number` stay
accepted for a transition period, then are flagged for review rather than renumbered.

## 4. Phases B–D (planned)

**B — Route backend**
- Migration: `sales_routes` + `ulid`, `area`, `status`/`is_active` kept, user stamps.
- `sales_route_schedules`: route, `day_of_week` (1–7), `sales_representative_id`, `vehicle_id`
  (nullable), `effective_from`, `effective_to`. Validation: one active route per rep per day
  (overlapping effective periods rejected); one rep per vehicle per day (unless the shared-vehicle
  rule is approved).
- `customer_route_assignments`: customer, route, `visit_sequence`, `effective_from`,
  `effective_to`, `assigned_by`, `ended_by`, `previous_route_id`. One open assignment per customer.
  `customers.sales_route_id` is kept in sync as the current pointer (backward compatible).
- Permissions: `distribution.routes.view`, `distribution.routes.manage`,
  `distribution.routes.assign_customers`.
- APIs under `/api/v1/distribution/routes…` (CRUD, activate/deactivate, schedules, customers
  assign/remove/reorder, unassigned customers, history).

**C — ERP screens** (Next.js, existing design system): route list, create/edit, route details,
customer assignment (assigned vs unassigned lists, search by name/code/phone/area, filter by
city, multi-select assign, drag/number reorder, grouped by area), rep/vehicle schedule by day with
conflict messages.

**D — GPS monitoring**
- `GET /gps/latest` (latest point per rep, last received, accuracy, status: `reporting` / `stale` /
  `no data` by configurable threshold).
- `GET /gps/history` (rep, date, optional route/vehicle/session), points + gaps (> N× interval),
  start/end times. Existing `/gps/route-history` kept.
- All behind `gps.view`; reps do not hold it.
- ERP map page (OpenStreetMap tiles via Leaflet — needs dependency approval): actual path from
  uploaded points only, chronological point list/playback, gaps, empty states. Planned route shown
  as the ordered customer list, **not** as map pins.

## 5. Decisions needed before numbering is built

1. **Number series.** Recommended: carve blocks out of the existing `INV-YYYY-NNNNNN` sequence
   (one official series; numbers are not in strict date order across reps). Alternative: a separate
   series per device (e.g. `INV-2026-D07-000123`). Tax/audit acceptance of either is a business
   and accountant decision.
2. **Block size and limits** (e.g. 200 per block, top-up below 30, max 2 open blocks per device,
   expiry at year end).
3. **Printed invoice vs server recalculation.** The server recalculates prices, discounts and tax,
   and rejects on stock, credit limit or discount limit. Once a customer holds a printed numbered
   invoice, rejection is no longer acceptable. Options: (a) server posts the invoice as printed and
   flags differences for review; (b) app blocks printing unless all checks pass on cached data and
   the server honours the cached price snapshot. This changes the agreed posting rules and needs
   approval.
4. **Printer.** No printing exists in the app. Which printer (Bluetooth ESC/POS thermal model?) and
   invoice layout?
5. **Number at year rollover** and offline invoices dated in the new year with an old-year number.
6. **Receipts / expenses row scope** (§2) and whether `sales_manager` should keep cost visibility
   (it does today, preserved).

## 6. Not implemented yet

Phases B, C, D, the numbering backend, the mobile changes and printing. Nothing has been deployed.

## 7. Test results

See the final delivery report for each phase. Phase A: `tests/Feature/Sales/RepresentativeDataSecurityTest.php`.

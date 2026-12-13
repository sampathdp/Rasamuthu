# Offline Invoice Numbering Audit

**Date:** 2026-12-13 · **Business requirement:** a representative can create and print an invoice while offline. The customer keeps the printed copy, so the official number must never change at sync.

## 1. Current lifecycle (verified in source)

| Step | Where | What happens |
|---|---|---|
| Sequence | `backend/app/Modules/Core/Services/DocumentNumberService.php`, table `document_sequences` | The row is locked `FOR UPDATE` inside the caller's transaction. Format `{PREFIX}-[{BRANCH}-]{YYYY}-{NNNNNN}` (`config/erp.php` → `document_numbers.sales_invoice`: prefix `INV`, padding 6, `per_branch` false). Resets yearly. A missing year row is created on a separate autocommit connection (a deadlock fix). Tested: 8 processes × 25 numbers, unique and gap-free (`ConcurrencyTest`). |
| Assignment | `SalesInvoiceService::createDraft` | The number is taken **when the draft is created**, for web and mobile alike. A cancelled draft keeps its number (a gap with an audit record). |
| Constraint | `sales_invoices.invoice_number` UNIQUE; `client_reference` UNIQUE (`SchemaMacros`) | — |
| Mobile local | `Mobile/lib/features/invoices/data/invoice_outbox.dart` | **The phone never creates a number.** The outbox item carries a ULID `client_transaction_id` and no number. |
| Sync payload | `SalesInvoiceSyncHandler::rules()` | No `invoice_number` field |
| Idempotency | `SyncBatchProcessor` | Unique `client_transaction_id` plus payload hash. Duplicate returns the original result. Different payload gives `CLIENT_ID_CONFLICT`. Item processing is locked `FOR UPDATE`. `createDraft` also short-circuits on an existing `client_reference`. |
| Retry | App | `failed` and network errors are retried with identical bytes. `rejected` is final. |
| Device ownership | `DeviceService::resolveActiveDevice` | Device must be active. If it is assigned to a representative with a user, only that user may sync. |
| Printing | `Mobile/lib/features/invoices/printing/*` (uncommitted) | Prints from the **server's** `SalesInvoice` only, so the number on paper is always the server number |
| Pending offline invoices | Outbox | They have no number and have never been printed with one |

**Answers.**

- *Is the current design safe?* Yes, for uniqueness. Two representatives can never get the same number.
- *Does it meet the requirement?* **No.** A customer served offline cannot receive a numbered printed invoice.

## 2. Does the architecture support server-reserved ranges safely?

Mostly yes. The pieces that already exist are the ones that matter for safety:

- a locked sequence row, so reserving a block is one `next_number += size` under the same lock;
- UNIQUE invoice numbers;
- device-to-representative binding;
- per-item idempotency.

What does **not** exist, and is the harder part:

1. **Offline drafting.** The app cannot price, check discounts or check credit without the network (MASTER_FEATURE_MATRIX M22, M34). Number blocks are useless until the app has cached master data.
2. **"Accept as printed" at sync.** Today the server recalculates prices, discounts, tax, stock and credit, and **rejects permanently** on any failure. Once a customer holds a printed invoice, rejection loses a legal document. This is a posting-rule change and needs approval (BD-03).
3. **Year rollover and closed periods.** A block from `INV-2026-…` used on an invoice dated in 2027 breaks the yearly sequence model. An invoice dated in a period closed before sync is rejected (ACC-08).

## 3. Recommended design

This refines `docs/ROUTES_GPS_INVOICE_NUMBERING_PLAN.md` §3, which this audit supports, with the additions marked ➕.

### 3.1 Tables

- `invoice_number_blocks`:
  - `ulid`, `document_type`, `branch_id`, `series_year`, `prefix`, `start_number`, `end_number`;
  - `mobile_device_id`, `sales_representative_id` (both NOT NULL);
  - `status` (`active` / `exhausted` / `revoked` / `expired`), `expires_at`;
  - `allocated_by`, `allocated_at`, `revoked_by`, `revoked_at`, `revocation_reason`;
  - CHECK `end >= start`; UNIQUE (`document_type`, `branch_id`, `series_year`, `start_number`).
- `reserved_invoice_numbers`, one row per number, never deleted:
  - `block_id`, `invoice_number` UNIQUE, `sequence_number`;
  - `status` (`available` / `used` / `voided` / `flagged`);
  - `sales_invoice_id` UNIQUE nullable, `client_transaction_id` UNIQUE nullable;
  - `used_at`, `voided_*`, `void_reason`.
- ➕ Add `sales_invoices.number_source` (`sequence` / `reserved`) and a `printed_at_device` timestamp in the payload, kept for audit.
- ➕ Add `sync_transactions.server_public_id` so duplicate acknowledgements return the invoice id (fixes G15).

### 3.2 APIs

| Endpoint | Permission | Purpose |
|---|---|---|
| `POST mobile/invoice-number-blocks` | `mobile.sync` + active device assigned to the caller | Allocate or top up. Refuse when the device already holds more than N unused numbers. |
| `GET mobile/invoice-number-blocks` | same | The device's blocks and usage, so the phone can reconcile after a reinstall |
| `POST mobile/invoice-numbers/void` (or sync type `invoice_number_void`) | same | Void an unused number with a reason |
| `GET mobile/invoice-number-blocks` (ERP) and `POST …/{id}/revoke` | `mobile.devices.manage` | Admin view and revoke |
| ➕ `GET mobile/master-data/*?since=` | `mobile.sync` | Price, discount, tax, credit and stock snapshot needed to draft offline (Stage 8 prerequisite) |

### 3.3 Flutter

- SQLite tables `number_blocks` and `number_usage`, written only from server responses.
- **One SQLite transaction** does three things:
  1. takes the lowest available number;
  2. marks it consumed with the `client_transaction_id`;
  3. inserts the outbox row with `invoice_number` in the payload.

  A crash leaves either all of these or none.
- The invoice is printed from the stored row. A reprint shows the same number and is marked "COPY".
- No number available: the app refuses to issue an official invoice. It warns below a threshold and tops up automatically when online.
- ➕ The app shows the snapshot date of the cached prices on the printout or the screen.

### 3.4 Sync rules (server)

1. An existing `client_transaction_id` returns the original result (unchanged).
2. Lock `reserved_invoice_numbers` `FOR UPDATE` by `invoice_number`.
3. Reject and audit-log if:
   - the number is unknown;
   - its block is not owned by this device **and** this representative;
   - the block is revoked *before* the invoice's `client_created_at`;
   - the number is already used by another `client_transaction_id`;
   - the number is voided.
4. `createDraft` takes the given number and does not call `DocumentNumberService::next`.
5. ➕ **Accept-as-printed** (needs BD-03 approval). The server does not reject a business-rule mismatch on a reserved-number invoice. It records the invoice **as printed**, then flags the differences for office review:
   - price or discount different from the current server value;
   - credit limit exceeded;
   - insufficient van stock, if negative stock on vans is allowed (BD-14);
   - closed period, posted to the next open period with a note (BD-08).
6. Mark the number `used` in the same transaction.

### 3.5 Unused, voided, lost and replaced devices

| Case | Handling |
|---|---|
| Unused at year end | The block `expires`. Remaining numbers are marked `voided` with reason `expired` by a scheduled job. They are never reissued. |
| Voided by the rep (misprint) | A void item through sync, with a reason. The printed copy should be collected. |
| Lost or stolen device | An admin blocks the device (tokens are revoked today) **and** revokes its blocks. Invoices already used offline but not yet synced are lost unless the phone returns. The numbers are flagged `missing`, for an audit report the accountant signs off. |
| Replaced device | Revoke the old blocks. New blocks go to the new device. Pending outbox items cannot move between devices (the `device_id` binding), so sync the old device first where possible. |

### 3.6 Existing pending offline invoices

They have no number and were never printed with one. **Keep the current path for them.** The server assigns the number at sync. Accept payloads without `invoice_number` for a transition period controlled by a setting. After that, flag them for review; never renumber silently.

### 3.7 Idempotency guarantee

The idempotency key stays `client_transaction_id`. Three independent constraints back it up:

- `sync_transactions.client_transaction_id` UNIQUE;
- `sales_invoices.client_reference` UNIQUE;
- `reserved_invoice_numbers.invoice_number` UNIQUE + `sales_invoice_id` UNIQUE.

Tests needed:

- parallel duplicate sync with reserved numbers;
- the same number sent under two client ids;
- a number from another device's block;
- a revoked block;
- allocation racing a web invoice (8 processes);
- an app crash between the number take and the outbox insert (SQLite transaction);
- a reprint shows the same number.

## 4. Single shared series or per-device series

| Option | Pros | Cons |
|---|---|---|
| **A. Blocks carved from the shared `INV-YYYY-NNNNNN` sequence** (recommended in the existing plan) | One official series, and web invoices continue after the block. No format change. | Numbers are not in date order across representatives. Unused numbers leave gaps that must be explained. |
| B. Per-device series (for example `INV-2026-D07-000123`) | Ownership is visible in the number. Gaps are per device. | Several series. Changes the number format. Needs tax/audit acceptance. |

**Recommendation (not an approved rule):** Option A. It reuses the tested sequence code. Whether the Inland Revenue and the auditor accept non-chronological numbers and voided gaps is an **accountant decision** (BD-01).

## 5. Decisions required before building

BD-01 (series), BD-02 (block size, top-up threshold, maximum open blocks, expiry), BD-03 (accept-as-printed versus block-printing-unless-valid), BD-04 (printer model and invoice layout), BD-05 (year rollover and closed periods), BD-14 (negative stock on vans). See [BUSINESS_DECISION_REGISTER.md](BUSINESS_DECISION_REGISTER.md).

## 6. Effort estimate (technical, person-days)

| Part | Days |
|---|---:|
| Backend tables, allocation, revoke, void, sync validation, accept-as-printed flags | 6 |
| Flutter number store, transactional consumption, offline print path, reprint, warnings | 6 |
| Master-data offline cache (prerequisite, shared with Stage 8) | 8 |
| Tests (backend concurrency and idempotency, Flutter crash-safety) and multi-device field test | 5 |
| **Total** | **25** |

# Database Audit

**Date:** 2026-12-13 · **Method:** reading the migrations in `backend/database/migrations/` (26 files) and the schema helpers in `backend/app/Modules/Core/Database/`. **No database was queried or changed.** The live schema was not inspected. The table catalog `docs/database/TABLE_CATALOG.md` is generated from a live schema by `erp:schema-docs`.

## 1. Overview

| Item | Finding |
|---|---|
| Engine | MySQL 8.4, InnoDB (asserted by `DatabaseIntegrityTest`) |
| Tables | 118 `Schema::create` calls across the migrations, including the Laravel `cache` and `jobs` tables. The last report said 117 before the route tables were added. |
| Migrations | 19 dated 2026-01-01 (foundation) plus 7 incremental ones (2026-12-11 to 2026-12-13): public ids, permission split, pricing and tax controls, cost permission, route management |
| Money and quantity | `amount`, `quantity`, `unitPrice`, `unitCost`, `rate` macros (`SchemaMacros.php`). DECIMAL only, never FLOAT (asserted). |
| IDs | Internal `BIGINT` keys plus a public `ulid` (`publicId` macro) on master and document tables. The transition from integer inputs on web write endpoints (ADR-0002) is still incomplete: `StoreSalesInvoiceRequest` and receipts accept both. |
| Audit fields | `userStamps`, `postingStamps` and `reversalStamps` macros; `audit_logs` table |
| Append-only | Database triggers on financial history tables (`DatabaseGuards::appendOnlyBody`, asserted by `test_financial_history_tables_are_append_only`) |
| CHECK constraints | Added through `DatabaseGuards::addCheck` (asserted) |
| FK indexes | Every FK column indexed (asserted by `test_every_foreign_key_column_is_indexed_and_references_exist`) |
| Delete policy | `restrictOnDelete` on referenced master data (asserted) |
| Soft deletes | Used on a few master tables (organisation, identity, products, distribution, party, inventory). Documents never delete; they cancel or reverse. |
| Idempotency | `client_reference` CHAR(26) UNIQUE through the `originColumns` macro on mobile-capable documents; `sync_transactions.client_transaction_id` UNIQUE; `idempotency_keys` |
| Document numbers | `document_sequences` row lock; UNIQUE numbers per document table |

## 2. Findings

| ID | Severity | Finding | Recommendation |
|---|---|---|---|
| DB-01 | Medium | **Duplicated "current route" state:** `customers.sales_route_id` is kept in sync with the open row in `customer_route_assignments` by application code (route-management migration `2026_12_13_000200`). A write that bypasses the service (an import, or a direct update in `CustomerService`) can make them disagree. | Add a consistency check to the existing reconciliation job, or make one source authoritative. Confirm that the customer import and update paths go through the route service. |
| DB-02 | Medium | **Schema ahead of the code.** Tables exist for purchase orders and invoices, supplier payments, returns, credit notes, banking, cheques, stock counts, free-issue schemes, tax payments and adjustments, attachments, manufacturing and payroll hooks. They have no services. | Not a defect, but there is a risk of half-written rows if someone writes to them by hand. Document them as "reserved". Do not seed them. |
| DB-03 | Low | `customers.latitude` and `customers.longitude` exist in the base schema (`2026_01_01_000800`) | **In use.** Filled by the mobile app while billing (`customer_location` sync item) and by the customer import; shown on the customer maps on the web and in the app. No geocoding. |
| DB-04 | Low | `sales_invoices.latitude` and `longitude` record where a mobile invoice was *created* (device fix). This is not customer location. | Keep. Covered by the GPS privacy decision (BD-21). |
| DB-05 | Medium | **No tables for invoice number reservation** | Planned: `invoice_number_blocks`, `reserved_invoice_numbers` (see INVOICE_NUMBERING_AUDIT). |
| DB-06 | Low | `sync_transactions` stores no server public id | Add `server_public_id` (G15) |
| DB-07 | Low | `gps_locations` will grow fast: about 1 point per minute per representative, so roughly 500 points a day per representative | `erp.gps.retention_days` = 365 with a scheduled purge exists (`bootstrap/app.php`). The retention period needs business approval (BD-21). Partitioning is suggested in the original design for later. |
| DB-08 | Low | The audit triggers need `log_bin_trust_function_creators=1`, or binary logging off, to install (Mobile live-test finding) | Production MySQL on cPanel must allow it. **Needs verification on the target host.** |
| DB-09 | Low | Mobile and backend schemas differ by design. The phone holds only `outbox` and `gps_points`. | When the offline cache is built (Stage 8), version the local schema (`sqflite` `onUpgrade`) and keep the server ULIDs as keys. |
| DB-10 | Info | `sales_invoices.price_list_id` does not record the list actually used, and there is no `product_price_id` per line (ACC-10) | Decide whether to add them (Phase 2.2 decision 15) |

## 3. Transaction boundaries and concurrency

| Operation | Boundary | Locks |
|---|---|---|
| Invoice posting | One `DB::transaction`: credit check, stock, journal, customer ledger, tax register, status | Invoice row, customer row, stock rows in sorted order, period (shared) |
| Receipt allocation | One transaction | Invoice and receipt rows in id order |
| Sync item | One transaction per item, with its acknowledgement | `sync_transactions` row `FOR UPDATE` |
| Numbering | Inside the caller's transaction | `document_sequences` row `FOR UPDATE` |
| Price create | Transaction plus overlap check | Tested with 6 processes (`PricingConcurrencyTest`) |

No unbounded transaction or missing lock was found on the posting paths.

## 4. Migration risks for upcoming work

- **Number reservation:** additive tables only. The `sales_invoice` sync payload gets an optional `invoice_number` during the transition.
- **Row-scope permissions** (`collections.receipts.view_all`, `expenses.view_all`): follow the pattern of `2026_12_13_000100`. Grant them to existing non-representative roles so nobody loses access.
- **Deploy path:** migrations run through `ops.php` only when new migration files are detected, with `continue-on-error`. A failed migration leaves the code ahead of the schema (see PRODUCTION_READINESS). Every new migration should be backward-compatible with the previous release.

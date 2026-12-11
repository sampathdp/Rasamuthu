# Database Design

MySQL 8.4 LTS · InnoDB · `utf8mb4_0900_ai_ci` · session time zone `+00:00` · strict SQL mode.
**116 tables** across 19 migrations (17 Phase 1 + 2 Phase 2.1). See [TABLE_CATALOG.md](TABLE_CATALOG.md) and [DATA_DICTIONARY.md](DATA_DICTIONARY.md), both generated from the live schema by `php artisan erp:schema-docs`.

## Conventions

| Concern | Rule | Implemented by |
|---|---|---|
| Primary keys | `BIGINT UNSIGNED AUTO_INCREMENT id` | `$table->id()` |
| Public identity | `ulid CHAR(26) UNIQUE` on API-exposed entities | `publicId()` macro, `HasPublicUlid` |
| Money | `DECIMAL(18,2)` | `amount()` macro |
| Quantity | `DECIMAL(18,4)` | `quantity()` |
| Unit price | `DECIMAL(18,4)` | `unitPrice()` |
| Unit cost | `DECIMAL(18,6)` | `unitCost()` |
| Inventory value | `DECIMAL(20,4)` | explicit |
| Rate (%) | `DECIMAL(9,4)` | `rate()` |
| Unit conversion | `DECIMAL(20,8)` | `conversionFactor()` |
| Floating point | **never**; asserted by `DatabaseIntegrityTest` | |
| Status / type | `VARCHAR` + PHP backed enum | [ADR-0004](../architecture/ADR/0004-varchar-statuses-with-php-enums.md) |
| Timestamps | UTC `TIMESTAMP` | `APP_TIMEZONE=UTC`, DB `+00:00` |
| Business dates | `DATE` in Asia/Colombo | `BusinessClock` |
| Who/when | `created_by`, `updated_by` FK users | `userStamps()` |
| Posting | `posted_at`, `posted_by` | `postingStamps()` |
| Reversal | `reversed_at`, `reversed_by`, `reversal_reason` | `reversalStamps()` |
| Origin | `origin` (web/mobile/system), `client_reference` CHAR(26) UNIQUE, `mobile_device_id` | `originColumns()` |
| Deletes | `RESTRICT` foreign keys on business data; `CASCADE` only for pure child lines of drafts and for pivot rows | |
| Soft delete | Master data (users, branches, products, customers, suppliers, vehicles, warehouses, representatives) | `softDeletes()` |
| Identifier length | ≤ 64 characters; long composite names are shortened explicitly (`uq_grn_items_line`) | |

## Layers of data

1. **Master data**: company, branches, users, chart of accounts, products, units, price lists, customers, suppliers, warehouses, vehicles, representatives, tax configuration.
2. **Documents**: draft → posted → reversed/cancelled business documents (invoices, receipts, adjustments, transfers, expenses …), each with header and lines.
3. **Ledgers** (append-only, source of truth):
   - `journal_entries` / `journal_entry_lines`: general ledger;
   - `stock_movements`: inventory;
   - `customer_ledger_entries` / `supplier_ledger_entries`: sub-ledgers;
   - `tax_transactions`: tax register;
   - `audit_logs`.
4. **Projections** (rebuildable from ledgers, verified by reconciliation): `inventory_balances`, `inventory_valuations`, document `balance_due` / `payment_status`.
5. **Integration**: `sync_batches`, `sync_transactions`, `sync_errors`, `idempotency_keys`, `gps_locations`, `personal_access_tokens`.

## Traceability

Every ledger row points back to the business event that produced it:

| Ledger | Source columns | Uniqueness (prevents double posting) |
|---|---|---|
| `journal_entries` | `source_type`, `source_id`, `source_event`, `source_reference` | UNIQUE (`source_type`, `source_id`, `source_event`); UNIQUE `reversal_of_id` |
| `stock_movements` | `source_type`, `source_id`, `source_line_id`, `source_reference` | UNIQUE `posting_key`; UNIQUE `reverses_movement_id` |
| `customer_ledger_entries` | `document_type`, `document_id`, `document_number`, `journal_entry_id` (NOT NULL) | written only inside the posting transaction of its journal |
| `tax_transactions` | `source_type`, `source_id`, `source_reference` | written only inside the posting transaction; reversals are negated rows |
| `sales_invoices` / `customer_receipts` / `expenses` | `client_reference` | UNIQUE (one document per mobile transaction) |
| `sync_transactions` | `client_transaction_id` | UNIQUE |

## Integrity enforcement

- **Foreign keys**: more than 150, every one indexed (asserted by tests).
- **CHECK constraints** (`chk_*`): non-negative amounts, `end_date > start_date`, `0 ≤ rate ≤ 100`, `total_amount = net_amount + tax_amount` on expenses, `quantity <> 0` on stock movements, source ≠ destination on transfers, coordinate ranges on GPS.
- **Triggers** (`trg_*`): see [ADR-0005](../architecture/ADR/0005-database-triggers-for-ledger-immutability.md).
- **Generated column**: `inventory_balances.batch_key = IFNULL(batch_id, 0)` (stored). MySQL unique indexes treat NULLs as distinct, so this makes the stock bucket key unique for non-batch items.

## Migrations

- Migrations are ordered by module (`2026_01_01_000100` organisation … `001600` tax register). Each has a working `down()`; a full `migrate:reset` has been verified.
- Triggers and CHECKs are created through `DatabaseGuards`, which no-ops on non-MySQL drivers. The system **requires MySQL 8.0.16 or later**; 8.4 LTS is the target.
- Never edit a migration that has run in production. Add a new migration.
- Phase 2.1 added two migrations and no tables:
  - `2026_12_11_000100_add_public_ids_to_master_reference_tables`: a backfilled, unique `ulid` on `product_categories`, `units_of_measure`, `tax_categories`, `customer_categories`, `payment_terms`, `price_lists` and `sales_routes`, plus `description` on `product_categories` and `units_of_measure`. Seeders add ULIDs automatically to any table that has the column.
  - `2026_12_11_000200_split_master_data_permissions`: data migration that replaces `master_data.view` / `master_data.manage` with per-resource permissions and carries role grants over (no-op on a fresh database).
- Phase 2.2 added two migrations and one table:
  - `2026_12_12_000100_add_pricing_and_tax_controls`:
    - a backfilled, unique `ulid` on `product_prices`, `tax_types` and `tax_rates`;
    - `product_prices.is_active` and `notes`;
    - `tax_rates.approved_at`, with existing rates backfilled as approved;
    - `tax_categories.requires_tax_rate`;
    - the new `discount_limits` table, with CHECKs: at least one limit, percent between 0 and 100, amount ≥ 0, dates in order.
  - `2026_12_12_000200_add_pricing_and_tax_permissions`: data migration that adds the five pricing and tax permissions and grants them to `administrator` (no-op on a fresh database; the seeder applies the templates).
- **Soft deletes do not trigger foreign keys.** Before master data is archived, `Core\Database\ReferenceGuard` reads every foreign key that points at the table from `information_schema` (ignoring `ON DELETE CASCADE` children such as contacts) and refuses if any row references it. New tables are covered without code changes.

## Phase 2 and 3 compatibility

The Phase 1 schema already contains the hooks future phases need, so they will not require breaking changes:

- `products.is_manufactured`, `product_type` (raw_material, packaging_material, semi_finished, finished_good);
- movement types `production_issue` / `production_receipt` / `production_wastage`;
- warehouse type `work_in_progress`;
- account mappings `work_in_progress`, `production_variance`, `salaries_expense`, `salaries_payable`;
- EPF/ETF payable accounts in the chart;
- `departments`;
- a planned `employee_id` link on `sales_representatives`.

Full designs: [Phase 2](../future/PHASE2_MANUFACTURING_DESIGN.md), [Phase 3](../future/PHASE3_HR_PAYROLL_DESIGN.md).

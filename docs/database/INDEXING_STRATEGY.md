# Indexing Strategy

## Principles

1. **Every foreign key is indexed.** InnoDB creates an index automatically when none exists; `DatabaseIntegrityTest::test_every_foreign_key_column_is_indexed_and_references_exist` asserts this for all foreign keys.
2. **Business uniqueness lives in the database**, not just in code:
   - document numbers (`invoice_number`, `receipt_number`, `entry_number` …);
   - `(source_type, source_id, source_event)` on journals;
   - `posting_key` and `reverses_movement_id` on stock movements;
   - `client_reference` / `client_transaction_id` for mobile;
   - `(tax_type_id, tax_category_id, effective_from)` on rates;
   - `(price_list_id, product_id, unit_id, effective_from)` on prices;
   - `(user_id, idempotency_key)`;
   - `(mobile_device_id, client_batch_id)`;
   - `(mobile_device_id, client_point_id)` for GPS.
3. **Composite indexes follow the query**: equality columns first, then the range or sort column.
4. **No speculative indexes.** Report-specific indexes are added once a measured query needs them (EXPLAIN on production-sized data).

## Key composite indexes and the queries they serve

| Index | Query |
|---|---|
| `stock_movements (product_id, warehouse_id, movement_date, id)` | stock card, movement listing in posting order |
| `stock_movements (source_type, source_id)` | reverse a document's movements |
| `inventory_balances UNIQUE (product_id, warehouse_id, location_id, batch_key)` | bucket lock `FOR UPDATE` (record lock, no gap) |
| `inventory_valuations UNIQUE (product_id, warehouse_id)` | valuation lock |
| `journal_entry_lines (account_id, entry_date)` (entry date is denormalised onto lines) + `journal_entries (status, entry_date)` | trial balance, general ledger, P&L without scanning headers |
| `journal_entry_lines (customer_id / supplier_id / vehicle_id / sales_representative_id, entry_date)` | dimension analysis |
| `accounting_periods (start_date, end_date)` | period lookup per posting |
| `sales_invoices (customer_id, payment_status, due_date)`, `(sales_representative_id, invoice_date)`, `(status, invoice_date)` | credit exposure and aging, rep sales reports, invoice lists |
| `customer_ledger_entries (customer_id, entry_date, id)` | customer balance and statement as of a date |
| `customers (sales_route_id, status)`, `(default_sales_representative_id, status)` | route lists for mobile download |
| `gps_locations (sales_representative_id, recorded_at)` | route history per day |
| `tax_rates (tax_type_id, tax_category_id, effective_from)` | rate as of date |
| `product_prices (product_id, effective_from)` | price as of date |

## Locking and indexes

Row locks in InnoDB are index locks. Every `SELECT … FOR UPDATE` in the posting services uses an equality match on a complete unique key, so it takes a **record lock only** (no gap lock). Locks are always acquired in sorted key order, which avoids deadlocks between postings that touch the same products in different orders. Projection rows are inserted only when missing, so `INSERT IGNORE` shared locks are never upgraded. The parallel-process tests in `tests/Feature/Concurrency` verify this.

## Growth tables

`stock_movements`, `journal_entry_lines`, `audit_logs`, `gps_locations` and `customer_ledger_entries` grow without bound:

- Keep them narrow and append-only.
- GPS points are purged after `ERP_GPS_RETENTION_DAYS` (default 365).
- Partitioning by year is a future option for `gps_locations` and `audit_logs`, once volumes are measured. It is not implemented.

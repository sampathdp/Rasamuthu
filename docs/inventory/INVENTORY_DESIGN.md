# Inventory Design

## Model

- **Warehouse**: any place stock can be. Types: `general`, `raw_material`, `work_in_progress`, `packing`, `finished_goods`, `damaged`, `returns`, `vehicle` ([ADR-0011](../architecture/ADR/0011-vehicles-are-warehouses.md)). Flags:
  - `allow_negative_stock` (default false);
  - `is_sellable_stock` (invoices may only issue from sellable warehouses);
  - optional `inventory_account_id` (overrides the `inventory` mapping).
- **Location**: a bin inside a warehouse. A `MAIN` location is created automatically for every warehouse.
- **Batch**: optional lot with manufacture/expiry dates, for products with `is_batch_tracked`.
- **Units**: every product has a base unit. `product_units` defines other units with `factor_to_base` (DECIMAL 20,8); for example BOX = 24 PKT. Stock is always held in the base unit. Movements also keep the entered unit, entered quantity and factor for audit.

## Ledger first

`stock_movements` is the **source of truth** and is append-only (database triggers). Each row records:

- movement type, product, warehouse, location, batch, signed quantity (base unit);
- entered unit, entered quantity and factor;
- unit cost and total cost;
- the bucket and valuation balances after the movement;
- the source document (`source_type`, `source_id`, `source_line_id`, `source_reference`);
- `created_by`.

Movement types:

- `opening_stock`, `purchase_receipt`, `purchase_return`;
- `sales_issue`, `sales_return`;
- `transfer_out`, `transfer_in`;
- `adjustment_in`, `adjustment_out`, `count_gain`, `count_loss`, `damage_write_off`;
- `production_issue`, `production_receipt`, `production_wastage` (Phase 2);
- `reversal`.

**No stock changes without a movement.** Only `InventoryLedgerService::post()` changes stock. It writes the movement and updates the two projections in the same transaction:

| Projection | Key | Holds |
|---|---|---|
| `inventory_balances` | product, warehouse, location, batch (`batch_key`) | quantity on hand, reserved |
| `inventory_valuations` | product, warehouse | quantity, total value, average unit cost |

## Posting algorithm (`InventoryLedgerService::post`)

1. Validate:
   - the product exists and is stock-tracked;
   - the warehouse is active and owns the location;
   - the quantity is not zero;
   - a batch is given when the product is batch-tracked;
   - the cost is not negative.
2. Ensure projection rows exist. Existing rows are found with a plain read, and only missing rows are inserted. Inserting existing rows with `INSERT IGNORE` would take shared locks that deadlock when upgraded; the parallel tests found this.
3. Lock valuation rows, then balance rows, `FOR UPDATE` in **sorted key order**. Concurrent postings touching the same products therefore queue instead of deadlocking.
4. For each movement:
   - an issue costs at the current average;
   - a receipt costs at its given cost (or the current average when none is given);
   - a transfer-in inherits the exact cost of its paired transfer-out (`inheritCostFromIndex`);
   - negative stock is checked against the bucket (`INSUFFICIENT_STOCK`, HTTP 422) unless the warehouse allows it;
   - insert the movement (`posting_key` UNIQUE prevents double posting; a duplicate raises `DUPLICATE_STOCK_POSTING`);
   - update both projections.
5. `reverseSource()` posts the exact opposite of every movement of a document at its original unit cost. `reverses_movement_id` is UNIQUE, so a document can be reversed only once.

## Documents implemented

| Document | Service | Notes |
|---|---|---|
| Stock adjustment | `StockAdjustmentService` | Reason decides direction (increase/decrease/both) and offset account; posts movements and journal |
| Stock transfer | `StockTransferService` | Single ledger call (out + in), exact value moved; journal only if inventory accounts differ; types `standard`, `vehicle_load`, `vehicle_unload` |
| Sales invoice | `SalesInvoiceService` | `sales_issue` at weighted average; cost stored per line (`cost_amount`) for COGS |
| Goods received note | `GoodsReceivedNoteService` | `purchase_receipt` at the entered unit cost (converted to the base unit); journal Dr warehouse inventory, Cr goods received not invoiced; draft, update, post and cancel through `purchasing/grns` |
| Stock count | tables only | Posting count differences is planned |
| Purchase return / sales return / production | tables only | Planned |

## Reconciliation (`InventoryReconciliationService`)

Runs daily (`erp:inventory-reconcile`, 01:30 Asia/Colombo) and on demand (`POST /api/v1/inventory/reconcile`). It checks three things:

1. **Bucket check**: Σ movement quantity per product/warehouse/location/batch = `inventory_balances.quantity_on_hand`.
2. **Valuation check**: Σ movement quantity and Σ movement cost per product/warehouse = `inventory_valuations`.
3. **GL check**: Σ inventory valuations (money scale) = net balance of all inventory GL accounts (the mapping, warehouse overrides and category overrides).

The result reports:

- `ledger_matches_projections`;
- `gl_matches_inventory`;
- `balanced` (true only when both hold; GL is skipped if mappings are missing);
- the mismatching rows.

The command exits non-zero when unbalanced, so monitoring can alert. Tests cover drift detection and GL differences, including stock received without a journal.

## Concurrency guarantees (tested with parallel processes)

- 8 processes issuing 160 units against 100 in stock: exactly 100 succeed, 60 get `INSUFFICIENT_STOCK`, the final quantity is 0, and the ledger reconciles.
- The same invoice posted by 6 processes at once: posted exactly once, with one set of movements.

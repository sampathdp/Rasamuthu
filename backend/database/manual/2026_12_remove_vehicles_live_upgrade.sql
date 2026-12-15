-- ============================================================================
-- LIVE UPGRADE: remove vehicles, stock is kept per sales representative.
-- MySQL 8. Run ONCE, in order. TAKE A FULL BACKUP FIRST (mysqldump).
-- Do not run `php artisan migrate:fresh` on live: it wipes the data.
-- Put the app in maintenance mode (php artisan down) while this runs.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- STEP 0. PRE-CHECKS (read only). Fix anything these return before STEP 1.
-- ---------------------------------------------------------------------------

-- 0a. A representative may own only ONE stock warehouse. Must return 0 rows.
SELECT va.sales_representative_id, COUNT(*) AS open_vehicles
FROM vehicle_assignments va
JOIN warehouses w ON w.vehicle_id = va.vehicle_id AND w.deleted_at IS NULL
WHERE va.assigned_to IS NULL
GROUP BY va.sales_representative_id
HAVING COUNT(*) > 1;
-- If rows appear: move the stock of the extra vehicle warehouses into one
-- (stock transfer in the app) or end one assignment, then re-check.

-- 0b. Vehicle warehouses holding stock but with NO open representative.
--     STEP 2 turns them into plain "general" warehouses; stock is NOT lost.
SELECT w.id, w.code, w.name, SUM(b.quantity_on_hand) AS qty
FROM warehouses w
LEFT JOIN vehicle_assignments va ON va.vehicle_id = w.vehicle_id AND va.assigned_to IS NULL
LEFT JOIN inventory_balances b ON b.warehouse_id = w.id
WHERE w.warehouse_type = 'vehicle' AND va.id IS NULL
GROUP BY w.id, w.code, w.name;

START TRANSACTION;

-- ---------------------------------------------------------------------------
-- STEP 1. Warehouses: link to representative instead of vehicle.
-- ---------------------------------------------------------------------------
ALTER TABLE warehouses
  ADD COLUMN sales_representative_id BIGINT UNSIGNED NULL AFTER warehouse_type;

-- ---------------------------------------------------------------------------
-- STEP 2. Backfill: the representative holding the vehicle today owns its stock.
-- ---------------------------------------------------------------------------
UPDATE warehouses w
JOIN vehicle_assignments va ON va.vehicle_id = w.vehicle_id AND va.assigned_to IS NULL
SET w.sales_representative_id = va.sales_representative_id,
    w.warehouse_type = 'representative'
WHERE w.warehouse_type = 'vehicle';

-- Vehicle warehouses nobody drives: keep the stock, make it a normal warehouse.
UPDATE warehouses SET warehouse_type = 'general' WHERE warehouse_type = 'vehicle';

-- Keep branch consistent with the representative.
UPDATE warehouses w
JOIN sales_representatives r ON r.id = w.sales_representative_id
SET w.branch_id = r.branch_id
WHERE w.warehouse_type = 'representative' AND w.branch_id <> r.branch_id
  AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.warehouse_id = w.id);

-- ---------------------------------------------------------------------------
-- STEP 3. Stock transfers: fill representative on old sheets, rename types.
-- ---------------------------------------------------------------------------
UPDATE stock_transfers t
JOIN warehouses w ON w.id IN (t.source_warehouse_id, t.destination_warehouse_id)
                 AND w.sales_representative_id IS NOT NULL
SET t.sales_representative_id = w.sales_representative_id
WHERE t.sales_representative_id IS NULL AND t.vehicle_id IS NOT NULL;

UPDATE stock_transfers SET transfer_type = 'representative_load'   WHERE transfer_type = 'vehicle_load';
UPDATE stock_transfers SET transfer_type = 'representative_unload' WHERE transfer_type = 'vehicle_unload';
UPDATE stock_transfers SET transfer_type = 'representative_damage' WHERE transfer_type = 'vehicle_damage';

-- ---------------------------------------------------------------------------
-- STEP 4. Document number sequences (keep the running numbers).
-- ---------------------------------------------------------------------------
UPDATE document_sequences SET document_type = 'representative_return' WHERE document_type = 'vehicle_return';
UPDATE document_sequences SET document_type = 'representative_damage' WHERE document_type = 'vehicle_damage';
DELETE FROM document_sequences WHERE document_type = 'vehicle';

-- ---------------------------------------------------------------------------
-- STEP 5. Permissions (permission_role rows go with them: ON DELETE CASCADE).
-- ---------------------------------------------------------------------------
DELETE FROM permissions WHERE code IN ('master_data.vehicles.view', 'master_data.vehicles.manage');

UPDATE permissions SET description = 'View stock balances and movements (limited to the user own representative stock without inventory.view_all)' WHERE code = 'inventory.view';
UPDATE permissions SET description = 'View stock of every warehouse and representative, and the stock dashboard' WHERE code = 'inventory.view_all';
UPDATE permissions SET description = 'Confirm receipt of a loading sheet for the user own representative stock' WHERE code = 'inventory.loading_sheets.confirm';
UPDATE permissions SET description = 'Create and post stock transfers / representative loading' WHERE code = 'inventory.transfer';
UPDATE permissions SET description = 'Create and update routes, plan representatives by weekday and assign customers to routes' WHERE code = 'distribution.routes.manage';

COMMIT;

-- ---------------------------------------------------------------------------
-- STEP 6. Drop vehicle columns. (DDL auto-commits in MySQL, so it runs after
-- the data steps above. Indexes that include vehicle_id are dropped first,
-- otherwise MySQL only shrinks them.)
-- ---------------------------------------------------------------------------
SET FOREIGN_KEY_CHECKS = 0;

ALTER TABLE warehouses
  DROP FOREIGN KEY warehouses_vehicle_id_foreign,
  DROP INDEX warehouses_vehicle_id_unique,
  DROP COLUMN vehicle_id,
  ADD UNIQUE KEY warehouses_sales_representative_id_unique (sales_representative_id),
  ADD CONSTRAINT warehouses_sales_representative_id_foreign
      FOREIGN KEY (sales_representative_id) REFERENCES sales_representatives (id) ON DELETE RESTRICT;

ALTER TABLE stock_transfers
  DROP FOREIGN KEY stock_transfers_vehicle_id_foreign,
  DROP INDEX stock_transfers_vehicle_id_transfer_date_index,
  DROP COLUMN vehicle_id;

ALTER TABLE sales_invoices
  DROP FOREIGN KEY sales_invoices_vehicle_id_foreign,
  DROP INDEX sales_invoices_vehicle_id_invoice_date_index,
  DROP COLUMN vehicle_id;

ALTER TABLE sales_returns
  DROP FOREIGN KEY sales_returns_vehicle_id_foreign,
  DROP COLUMN vehicle_id;

ALTER TABLE expenses
  DROP FOREIGN KEY expenses_vehicle_id_foreign,
  DROP INDEX expenses_vehicle_id_expense_date_index,
  DROP COLUMN vehicle_id;

ALTER TABLE gps_locations
  DROP FOREIGN KEY gps_locations_vehicle_id_foreign,
  DROP INDEX gps_locations_vehicle_id_recorded_at_index,
  DROP COLUMN vehicle_id;

ALTER TABLE daily_sales_sessions
  DROP FOREIGN KEY daily_sales_sessions_vehicle_id_foreign,
  DROP COLUMN vehicle_id;

ALTER TABLE journal_entry_lines
  DROP FOREIGN KEY journal_entry_lines_vehicle_id_foreign,
  DROP INDEX journal_entry_lines_vehicle_id_entry_date_index,
  DROP COLUMN vehicle_id;

ALTER TABLE sales_route_schedules
  DROP FOREIGN KEY sales_route_schedules_vehicle_id_foreign,
  DROP INDEX idx_route_schedules_vehicle_day,
  DROP COLUMN vehicle_id;

DROP TABLE vehicle_assignments;
DROP TABLE vehicles;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------------
-- STEP 7. Laravel migrations table. The migration files were edited/renamed;
-- tell Laravel they are already applied so `php artisan migrate` does nothing.
-- ---------------------------------------------------------------------------
DELETE FROM migrations WHERE migration = '2026_12_17_000200_backfill_vehicle_warehouses';
UPDATE migrations SET migration = '2026_12_17_000100_add_representative_stock_permissions'
 WHERE migration = '2026_12_17_000100_add_vehicle_stock_permissions';

-- ---------------------------------------------------------------------------
-- STEP 8. Verify (all must look right).
-- ---------------------------------------------------------------------------
SELECT warehouse_type, COUNT(*) FROM warehouses GROUP BY warehouse_type;
SELECT COUNT(*) AS reps_without_warehouse
FROM sales_representatives r
LEFT JOIN warehouses w ON w.sales_representative_id = r.id
WHERE w.id IS NULL AND r.deleted_at IS NULL;
SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE '%vehicle%';   -- must be empty

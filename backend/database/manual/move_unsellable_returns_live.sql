-- Move already posted expired/damaged customer returns into the branch's Returns & Damages store - live DB.
-- Same stock result as: php artisan erp:returns-to-damaged-store --apply
-- Only stock changes. Customer credit, invoices and journals are not touched.
-- Lines already in the store are skipped, so re-running is safe.
-- BACKUP THE DB FIRST, and run it while no representative is syncing. Paste the WHOLE file at once.

-- Returns saved as "sellable" by mistake, comma separated without spaces. Leave '' for none.
-- Example: SET @also_move = 'SRN-2026-000007,SRN-2026-000008';
SET @also_move = '';
SET @also_condition = 'expired';   -- expired or damaged, for the returns listed above

DROP TABLE IF EXISTS tmp_return_fix;
CREATE TABLE tmp_return_fix (
  line_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  store_id BIGINT UNSIGNED NOT NULL,
  store_location_id BIGINT UNSIGNED NOT NULL,
  old_condition VARCHAR(20) NOT NULL,
  new_condition VARCHAR(20) NOT NULL,
  old_warehouse_id BIGINT UNSIGNED NOT NULL,
  old_movement_id BIGINT UNSIGNED NULL
);

START TRANSACTION;

-- 1. The lines to move.
INSERT INTO tmp_return_fix
SELECT ri.id, s.id, l.id, ri.stock_condition,
       IF(ri.stock_condition = 'sellable', CONVERT(@also_condition USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(ri.stock_condition USING utf8mb4) COLLATE utf8mb4_unicode_ci),
       ri.return_warehouse_id, m.id
FROM sales_return_items ri
JOIN sales_returns r ON r.id = ri.sales_return_id AND r.status = 'posted'
JOIN products p ON p.id = ri.product_id AND p.is_stock_tracked = 1 AND (p.is_batch_tracked = 0 OR ri.batch_id IS NOT NULL)
JOIN warehouses ow ON ow.id = ri.return_warehouse_id AND ow.warehouse_type <> 'damaged'
JOIN warehouses s ON s.id = (SELECT MIN(d.id) FROM warehouses d
                             WHERE d.branch_id = r.branch_id AND d.warehouse_type = 'damaged' AND d.is_active = 1 AND d.deleted_at IS NULL)
JOIN warehouse_locations l ON l.warehouse_id = s.id AND l.is_default = 1
LEFT JOIN stock_movements m ON m.source_type = 'sales_return' AND m.source_id = r.id AND m.source_line_id = ri.id AND m.movement_type = 'sales_return'
WHERE (ri.stock_condition <> 'sellable'
       OR FIND_IN_SET(CONVERT(r.return_number USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                      CONVERT(@also_move USING utf8mb4) COLLATE utf8mb4_unicode_ci) > 0)
  AND (m.id IS NULL OR m.total_cost = 0);

-- 2. Take wrongly restocked goods back out of the warehouse they went into.
INSERT INTO stock_movements (ulid, posting_key, movement_type, product_id, warehouse_id, location_id, batch_id, quantity,
  entered_unit_id, entered_quantity, conversion_factor, unit_cost, total_cost, bucket_quantity_after, valuation_quantity_after,
  valuation_value_after, movement_date, source_type, source_id, source_line_id, source_reference, reverses_movement_id, created_at)
SELECT CONCAT('01', LEFT(UPPER(SHA2(CONCAT('return-fix-out:', m.id), 256)), 24)),
       CONCAT_WS(':', 'sales_return', m.source_id, m.id, 'reversal', m.warehouse_id, m.location_id, IFNULL(m.batch_id, 0)),
       'reversal', m.product_id, m.warehouse_id, m.location_id, m.batch_id, -m.quantity,
       m.entered_unit_id, -m.entered_quantity, m.conversion_factor, m.unit_cost, 0,
       b.quantity_on_hand - SUM(m.quantity) OVER (PARTITION BY m.product_id, m.warehouse_id, m.location_id, IFNULL(m.batch_id, 0) ORDER BY m.id),
       v.quantity - SUM(m.quantity) OVER (PARTITION BY m.product_id, m.warehouse_id ORDER BY m.id),
       v.total_value, m.movement_date, 'sales_return', m.source_id, m.id, m.source_reference, m.id, NOW()
FROM tmp_return_fix t
JOIN stock_movements m ON m.id = t.old_movement_id
JOIN inventory_balances b ON b.product_id = m.product_id AND b.warehouse_id = m.warehouse_id AND b.location_id = m.location_id AND b.batch_key = IFNULL(m.batch_id, 0)
JOIN inventory_valuations v ON v.product_id = m.product_id AND v.warehouse_id = m.warehouse_id
ORDER BY m.id;

-- 3. Receive every line into the Returns & Damages store at zero cost.
INSERT INTO stock_movements (ulid, posting_key, movement_type, product_id, warehouse_id, location_id, batch_id, quantity,
  entered_unit_id, entered_quantity, conversion_factor, unit_cost, total_cost, bucket_quantity_after, valuation_quantity_after,
  valuation_value_after, movement_date, source_type, source_id, source_line_id, source_reference, created_at)
SELECT CONCAT('01', LEFT(UPPER(SHA2(CONCAT('return-fix-in:', ri.id), 256)), 24)),
       CONCAT_WS(':', 'sales_return', r.id, ri.id, 'sales_return', t.store_id, t.store_location_id, IFNULL(ri.batch_id, 0)),
       'sales_return', ri.product_id, t.store_id, t.store_location_id, ri.batch_id, ri.base_quantity,
       ri.unit_id, ri.quantity, ri.conversion_factor, 0, 0,
       IFNULL(b.quantity_on_hand, 0) + SUM(ri.base_quantity) OVER (PARTITION BY ri.product_id, t.store_id, IFNULL(ri.batch_id, 0) ORDER BY ri.id),
       IFNULL(v.quantity, 0) + SUM(ri.base_quantity) OVER (PARTITION BY ri.product_id, t.store_id ORDER BY ri.id),
       IFNULL(v.total_value, 0), r.return_date, 'sales_return', r.id, ri.id, r.return_number, NOW()
FROM tmp_return_fix t
JOIN sales_return_items ri ON ri.id = t.line_id
JOIN sales_returns r ON r.id = ri.sales_return_id
LEFT JOIN inventory_balances b ON b.product_id = ri.product_id AND b.warehouse_id = t.store_id AND b.location_id = t.store_location_id AND b.batch_key = IFNULL(ri.batch_id, 0)
LEFT JOIN inventory_valuations v ON v.product_id = ri.product_id AND v.warehouse_id = t.store_id
ORDER BY ri.id;

-- 4. Update the stock on hand by exactly the movements added above.
INSERT INTO inventory_balances (product_id, warehouse_id, location_id, batch_id, quantity_on_hand, quantity_reserved, last_stock_movement_id, created_at, updated_at)
SELECT m.product_id, m.warehouse_id, m.location_id, m.batch_id, SUM(m.quantity), 0, MAX(m.id), NOW(), NOW()
FROM tmp_return_fix t
JOIN stock_movements m ON m.reverses_movement_id = t.old_movement_id
  OR (m.source_type = 'sales_return' AND m.movement_type = 'sales_return' AND m.source_line_id = t.line_id AND m.warehouse_id = t.store_id)
GROUP BY m.product_id, m.warehouse_id, m.location_id, m.batch_id
ON DUPLICATE KEY UPDATE quantity_on_hand = quantity_on_hand + VALUES(quantity_on_hand),
  last_stock_movement_id = VALUES(last_stock_movement_id), updated_at = NOW();

INSERT INTO inventory_valuations (product_id, warehouse_id, quantity, total_value, average_unit_cost, last_stock_movement_id, created_at, updated_at)
SELECT m.product_id, m.warehouse_id, SUM(m.quantity), 0, 0, MAX(m.id), NOW(), NOW()
FROM tmp_return_fix t
JOIN stock_movements m ON m.reverses_movement_id = t.old_movement_id
  OR (m.source_type = 'sales_return' AND m.movement_type = 'sales_return' AND m.source_line_id = t.line_id AND m.warehouse_id = t.store_id)
GROUP BY m.product_id, m.warehouse_id
ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity),
  average_unit_cost = IF(quantity > 0, total_value / quantity, average_unit_cost),
  last_stock_movement_id = VALUES(last_stock_movement_id), updated_at = NOW();

-- 5. Point the return lines at the store (this is what the report shows) and keep an audit trail.
UPDATE sales_return_items ri
JOIN tmp_return_fix t ON t.line_id = ri.id
SET ri.stock_condition = t.new_condition, ri.return_warehouse_id = t.store_id, ri.return_location_id = t.store_location_id, ri.updated_at = NOW();

INSERT INTO audit_logs (ulid, event, module, auditable_type, auditable_id, description, old_values, new_values, created_at)
SELECT CONCAT('01', LEFT(UPPER(SHA2(CONCAT('return-fix-audit:', t.line_id), 256)), 24)),
       'sales_return_moved_to_damaged_store', 'sales', 'App\\Modules\\Sales\\Models\\SalesReturn', ri.sales_return_id, 'Corrected by SQL',
       JSON_OBJECT('stock_condition', t.old_condition, 'return_warehouse_id', t.old_warehouse_id),
       JSON_OBJECT('line_number', ri.line_number, 'stock_condition', t.new_condition, 'return_warehouse_id', t.store_id), NOW()
FROM tmp_return_fix t JOIN sales_return_items ri ON ri.id = t.line_id;

COMMIT;
DROP TABLE tmp_return_fix;

-- 6. Check: every line and where it is now.
SELECT r.return_number, p.name AS product, ri.base_quantity, ri.stock_condition, w.name AS store
FROM sales_return_items ri
JOIN sales_returns r ON r.id = ri.sales_return_id
JOIN products p ON p.id = ri.product_id
JOIN warehouses w ON w.id = ri.return_warehouse_id
ORDER BY ri.id;

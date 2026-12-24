-- LIVE UPGRADE: migrations 2027_01_01 to 2027_01_06 as one script (MySQL 8).
-- BACK UP THE DATABASE FIRST. Table changes cannot be rolled back.
-- Paste the whole file into phpMyAdmin (SQL tab) with the live database selected.
-- Safe to run again: a step already recorded in "migrations" is skipped.
-- Negative stock is allowed: it becomes a layer below zero, filled by the next stock received.

DROP PROCEDURE IF EXISTS erp_upgrade_2027_01;

DELIMITER $$

CREATE PROCEDURE erp_upgrade_2027_01()
BEGIN
    DECLARE next_batch INT;
    SELECT COALESCE(MAX(batch), 0) + 1 INTO next_batch FROM migrations;

    -- 1. Production batch prices
    IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2027_01_01_000100_create_production_entry_item_prices_table') THEN
        CREATE TABLE IF NOT EXISTS production_entry_item_prices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            production_entry_item_id BIGINT UNSIGNED NOT NULL,
            price_list_id BIGINT UNSIGNED NOT NULL,
            price DECIMAL(18,4) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            UNIQUE KEY uq_production_entry_item_prices (production_entry_item_id, price_list_id),
            CONSTRAINT production_entry_item_prices_production_entry_item_id_foreign FOREIGN KEY (production_entry_item_id) REFERENCES production_entry_items (id) ON DELETE CASCADE,
            CONSTRAINT production_entry_item_prices_price_list_id_foreign FOREIGN KEY (price_list_id) REFERENCES price_lists (id) ON DELETE RESTRICT,
            CONSTRAINT chk_production_entry_item_prices_non_negative CHECK (price >= 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        INSERT INTO migrations (migration, batch) VALUES ('2027_01_01_000100_create_production_entry_item_prices_table', next_batch);
    END IF;

    -- 2. FIFO stock layers, with opening layers for stock already on hand
    IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2027_01_02_000100_create_stock_layer_tables') THEN
        CREATE TABLE IF NOT EXISTS stock_layers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            product_id BIGINT UNSIGNED NOT NULL,
            warehouse_id BIGINT UNSIGNED NOT NULL,
            batch_id BIGINT UNSIGNED NULL,
            batch_reference VARCHAR(60) NULL,
            layer_date DATE NOT NULL,
            unit_cost DECIMAL(18,6) NOT NULL DEFAULT 0,
            remaining_quantity DECIMAL(18,4) NOT NULL DEFAULT 0,
            remaining_value DECIMAL(20,4) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL,
            KEY idx_stock_layers_fifo (product_id, warehouse_id, layer_date, id),
            CONSTRAINT stock_layers_product_id_foreign FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE RESTRICT,
            CONSTRAINT stock_layers_warehouse_id_foreign FOREIGN KEY (warehouse_id) REFERENCES warehouses (id) ON DELETE RESTRICT,
            CONSTRAINT stock_layers_batch_id_foreign FOREIGN KEY (batch_id) REFERENCES inventory_batches (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        CREATE TABLE IF NOT EXISTS stock_layer_prices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            stock_layer_id BIGINT UNSIGNED NOT NULL,
            price_list_id BIGINT UNSIGNED NOT NULL,
            unit_id BIGINT UNSIGNED NOT NULL,
            price DECIMAL(18,4) NOT NULL DEFAULT 0,
            UNIQUE KEY uq_stock_layer_prices (stock_layer_id, price_list_id, unit_id),
            CONSTRAINT stock_layer_prices_stock_layer_id_foreign FOREIGN KEY (stock_layer_id) REFERENCES stock_layers (id) ON DELETE CASCADE,
            CONSTRAINT stock_layer_prices_price_list_id_foreign FOREIGN KEY (price_list_id) REFERENCES price_lists (id) ON DELETE RESTRICT,
            CONSTRAINT stock_layer_prices_unit_id_foreign FOREIGN KEY (unit_id) REFERENCES units_of_measure (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        CREATE TABLE IF NOT EXISTS stock_layer_entries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            stock_movement_id BIGINT UNSIGNED NOT NULL,
            stock_layer_id BIGINT UNSIGNED NOT NULL,
            quantity DECIMAL(18,4) NOT NULL,
            value DECIMAL(20,4) NOT NULL,
            returned_quantity DECIMAL(18,4) NOT NULL DEFAULT 0,
            returned_value DECIMAL(20,4) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT stock_layer_entries_stock_movement_id_foreign FOREIGN KEY (stock_movement_id) REFERENCES stock_movements (id) ON DELETE RESTRICT,
            CONSTRAINT stock_layer_entries_stock_layer_id_foreign FOREIGN KEY (stock_layer_id) REFERENCES stock_layers (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        IF NOT EXISTS (SELECT 1 FROM stock_layers) THEN
            -- One layer per batch, below zero where stock is negative. The last batch takes the
            -- rounding rest, so layers add up to the valuation exactly.
            INSERT INTO stock_layers (product_id, warehouse_id, batch_id, layer_date, unit_cost, remaining_quantity, remaining_value, created_at, updated_at)
            SELECT product_id, warehouse_id, batch_id, CURDATE(),
                IF(quantity <> 0, TRUNCATE(ABS(layer_value / quantity), 6), average_cost),
                quantity, layer_value, NOW(), NOW()
            FROM (
                SELECT s.*,
                    IF(position = batches, total_value - SUM(share) OVER (PARTITION BY valuation_id) + share, share) AS layer_value
                FROM (
                    SELECT v.id AS valuation_id, v.product_id, v.warehouse_id, b.batch_id, COALESCE(b.quantity, 0) AS quantity,
                        v.total_value, v.average_unit_cost AS average_cost,
                        TRUNCATE(IF(v.quantity <> 0, v.total_value / v.quantity, v.average_unit_cost) * COALESCE(b.quantity, 0), 4) AS share,
                        ROW_NUMBER() OVER (PARTITION BY v.id ORDER BY b.batch_id) AS position,
                        COUNT(*) OVER (PARTITION BY v.id) AS batches
                    FROM inventory_valuations v
                    LEFT JOIN (
                        SELECT product_id, warehouse_id, batch_id, SUM(quantity_on_hand) AS quantity
                        FROM inventory_balances
                        GROUP BY product_id, warehouse_id, batch_id
                        HAVING SUM(quantity_on_hand) <> 0
                    ) b ON b.product_id = v.product_id AND b.warehouse_id = v.warehouse_id
                    WHERE b.quantity IS NOT NULL OR v.total_value <> 0
                ) s
            ) layers
            ORDER BY valuation_id, batch_id;

            -- Current list prices become the prices of the opening layers.
            INSERT INTO stock_layer_prices (stock_layer_id, price_list_id, unit_id, price)
            SELECT l.id, p.price_list_id, p.unit_id, MAX(p.price)
            FROM stock_layers l
            JOIN product_prices p ON p.product_id = l.product_id AND p.is_active = 1
                AND p.effective_from <= CURDATE() AND (p.effective_to IS NULL OR p.effective_to >= CURDATE())
            JOIN price_lists pl ON pl.id = p.price_list_id AND pl.is_active = 1
            GROUP BY l.id, p.price_list_id, p.unit_id
            HAVING COUNT(*) = 1;
        END IF;
        INSERT INTO migrations (migration, batch) VALUES ('2027_01_02_000100_create_stock_layer_tables', next_batch);
    END IF;

    -- 3. Price source on invoice lines
    IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2027_01_03_000100_add_price_source_to_sales_invoice_items') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sales_invoice_items' AND column_name = 'price_source') THEN
            ALTER TABLE sales_invoice_items ADD COLUMN price_source VARCHAR(10) NULL AFTER unit_price;
        END IF;
        INSERT INTO migrations (migration, batch) VALUES ('2027_01_03_000100_add_price_source_to_sales_invoice_items', next_batch);
    END IF;

    -- 4. Negative stock limit
    IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2027_01_04_000100_add_negative_stock_limit_to_products') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'negative_stock_limit') THEN
            ALTER TABLE products ADD COLUMN negative_stock_limit DECIMAL(18,4) NOT NULL DEFAULT 100 AFTER reorder_quantity;
        END IF;
        IF EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'stock_layers' AND constraint_name = 'chk_stock_layers_remaining') THEN
            ALTER TABLE stock_layers DROP CONSTRAINT chk_stock_layers_remaining;
        END IF;
        INSERT INTO migrations (migration, batch) VALUES ('2027_01_04_000100_add_negative_stock_limit_to_products', next_batch);
    END IF;

    -- 5. Free issue deduction on return lines
    IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2027_01_05_000100_add_free_issue_deduction_to_sales_return_items') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sales_return_items' AND column_name = 'free_issue_deduction') THEN
            ALTER TABLE sales_return_items ADD COLUMN free_issue_deduction DECIMAL(18,2) NOT NULL DEFAULT 0 AFTER line_total;
        END IF;
        INSERT INTO migrations (migration, batch) VALUES ('2027_01_05_000100_add_free_issue_deduction_to_sales_return_items', next_batch);
    END IF;

    -- 6. Batch details on stock adjustment lines
    IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2027_01_06_000100_add_batch_details_to_stock_adjustment_items') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'stock_adjustment_items' AND column_name = 'batch_reference') THEN
            ALTER TABLE stock_adjustment_items ADD COLUMN batch_reference VARCHAR(60) NULL AFTER batch_id;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'stock_adjustment_items' AND column_name = 'sale_prices') THEN
            ALTER TABLE stock_adjustment_items ADD COLUMN sale_prices JSON NULL AFTER unit_cost;
        END IF;
        INSERT INTO migrations (migration, batch) VALUES ('2027_01_06_000100_add_batch_details_to_stock_adjustment_items', next_batch);
    END IF;
END$$

DELIMITER ;

CALL erp_upgrade_2027_01();
DROP PROCEDURE erp_upgrade_2027_01;

-- Check: all six must be listed.
SELECT migration, batch FROM migrations WHERE migration LIKE '2027_01_0%' ORDER BY migration;

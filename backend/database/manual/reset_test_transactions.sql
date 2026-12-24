-- TEST RESET: deletes all sales, stock, purchase, collection, banking and expense transactions.
-- LOCAL / TEST DATABASE ONLY. Cannot be undone. Back up first:
--   mysqldump -u root -p --single-transaction --triggers wellawaya_erp > backup_before_reset.sql
--
-- KEEPS: products, prices, customers, suppliers, users, routes, warehouses, chart of accounts,
--        opening balances (accounting + customer + supplier), opening stock, document numbers, audit log.
--
-- Run the whole file with the mysql client (it uses DELIMITER). From the mysql prompt:
--   use wellawaya_erp;
--   source d:/React/Rasamuthu/backend/database/manual/reset_test_transactions.sql
-- If it stops on an error, fix it and run the whole file again (this also restores the triggers).

SET FOREIGN_KEY_CHECKS = 0;

-- Sales
TRUNCATE TABLE sales_invoice_item_taxes;
TRUNCATE TABLE sales_invoice_items;
TRUNCATE TABLE sales_invoices;
TRUNCATE TABLE sales_return_items;
TRUNCATE TABLE sales_returns;
TRUNCATE TABLE customer_credit_note_allocations;
TRUNCATE TABLE customer_credit_note_items;
TRUNCATE TABLE customer_credit_notes;
TRUNCATE TABLE customer_receipt_allocations;
TRUNCATE TABLE customer_receipt_payments;
TRUNCATE TABLE customer_receipts;
TRUNCATE TABLE daily_sales_sessions;
TRUNCATE TABLE gps_route_matches;
TRUNCATE TABLE gps_locations;

-- Money
TRUNCATE TABLE expenses;
TRUNCATE TABLE cheques;
TRUNCATE TABLE bank_deposit_items;
TRUNCATE TABLE bank_deposits;
TRUNCATE TABLE bank_reconciliation_lines;
TRUNCATE TABLE bank_reconciliations;
TRUNCATE TABLE bank_statement_lines;
TRUNCATE TABLE bank_transactions;
TRUNCATE TABLE tax_transactions;
TRUNCATE TABLE tax_payments;
TRUNCATE TABLE tax_adjustments;

-- Purchasing
TRUNCATE TABLE purchase_order_items;
TRUNCATE TABLE purchase_orders;
TRUNCATE TABLE goods_received_note_items;
TRUNCATE TABLE goods_received_notes;
TRUNCATE TABLE purchase_invoice_item_taxes;
TRUNCATE TABLE purchase_invoice_items;
TRUNCATE TABLE purchase_invoices;
TRUNCATE TABLE purchase_return_items;
TRUNCATE TABLE purchase_returns;
TRUNCATE TABLE supplier_payment_allocations;
TRUNCATE TABLE supplier_payments;
TRUNCATE TABLE supplier_credit_note_allocations;
TRUNCATE TABLE supplier_credit_notes;

-- Stock documents
TRUNCATE TABLE stock_transfer_items;
TRUNCATE TABLE stock_transfers;
TRUNCATE TABLE stock_adjustment_items;
TRUNCATE TABLE stock_adjustments;
TRUNCATE TABLE stock_count_items;
TRUNCATE TABLE stock_counts;
TRUNCATE TABLE production_entry_item_prices;
TRUNCATE TABLE production_entry_items;
TRUNCATE TABLE production_entries;

-- Mobile sync
TRUNCATE TABLE sync_errors;
TRUNCATE TABLE sync_transactions;
TRUNCATE TABLE sync_batches;
TRUNCATE TABLE idempotency_keys;

-- Protected tables: drop delete triggers, delete all except opening rows, recreate.
DROP TRIGGER IF EXISTS trg_stock_movements_no_delete;
DROP TRIGGER IF EXISTS trg_journal_entries_before_delete;
DROP TRIGGER IF EXISTS trg_journal_entry_lines_before_delete;
DROP TRIGGER IF EXISTS trg_customer_ledger_no_delete;
DROP TRIGGER IF EXISTS trg_supplier_ledger_no_delete;

TRUNCATE TABLE stock_layer_entries;
TRUNCATE TABLE stock_layer_prices;
TRUNCATE TABLE stock_layers;
DELETE FROM stock_movements WHERE movement_type <> 'opening_stock';

DELETE l FROM journal_entry_lines l
  JOIN journal_entries j ON j.id = l.journal_entry_id
 WHERE j.journal_source <> 'opening_balance';
DELETE FROM journal_entries WHERE journal_source <> 'opening_balance';

DELETE FROM customer_ledger_entries WHERE document_type NOT LIKE '%opening_balance%';
DELETE FROM supplier_ledger_entries WHERE document_type NOT LIKE '%opening_balance%';

DELIMITER ;;
CREATE TRIGGER trg_stock_movements_no_delete BEFORE DELETE ON stock_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements is append-only and cannot be modified'; END;;

CREATE TRIGGER trg_journal_entries_before_delete BEFORE DELETE ON journal_entries FOR EACH ROW
BEGIN
    IF OLD.status <> 'draft' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries cannot be deleted';
    END IF;
END;;

CREATE TRIGGER trg_journal_entry_lines_before_delete BEFORE DELETE ON journal_entry_lines FOR EACH ROW
BEGIN
    DECLARE v_status VARCHAR(20);
    SELECT status INTO v_status FROM journal_entries WHERE id = OLD.journal_entry_id;
    IF v_status IS NULL OR v_status <> 'draft' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lines of a posted journal entry are immutable';
    END IF;
END;;

CREATE TRIGGER trg_customer_ledger_no_delete BEFORE DELETE ON customer_ledger_entries FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_ledger_entries is append-only and cannot be modified'; END;;

CREATE TRIGGER trg_supplier_ledger_no_delete BEFORE DELETE ON supplier_ledger_entries FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'supplier_ledger_entries is append-only and cannot be modified'; END;;
DELIMITER ;

-- Rebuild stock balances from the opening stock that was kept.
TRUNCATE TABLE inventory_balances;
INSERT INTO inventory_balances (product_id, warehouse_id, location_id, batch_id, quantity_on_hand, quantity_reserved, last_stock_movement_id, created_at, updated_at)
SELECT product_id, warehouse_id, location_id, batch_id, SUM(quantity), 0, MAX(id), NOW(), NOW()
  FROM stock_movements
 GROUP BY product_id, warehouse_id, location_id, batch_id;

TRUNCATE TABLE inventory_valuations;
INSERT INTO inventory_valuations (product_id, warehouse_id, quantity, total_value, average_unit_cost, last_stock_movement_id, created_at, updated_at)
SELECT product_id, warehouse_id, SUM(quantity), SUM(total_cost),
       IF(SUM(quantity) = 0, 0, SUM(total_cost) / SUM(quantity)), MAX(id), NOW(), NOW()
  FROM stock_movements
 GROUP BY product_id, warehouse_id;

-- FIFO layers: one per opening stock movement that was kept, without batch sale prices.
INSERT INTO stock_layers (product_id, warehouse_id, batch_id, layer_date, unit_cost, remaining_quantity, remaining_value, created_at, updated_at)
SELECT product_id, warehouse_id, batch_id, movement_date, unit_cost, quantity, total_cost, NOW(), NOW()
  FROM stock_movements
 WHERE quantity > 0
 ORDER BY movement_date, id;

SET FOREIGN_KEY_CHECKS = 1;

-- Check
SELECT (SELECT COUNT(*) FROM sales_invoices)  AS invoices,
       (SELECT COUNT(*) FROM stock_movements) AS opening_stock_rows,
       (SELECT COUNT(*) FROM journal_entries) AS opening_journals,
       (SELECT COUNT(*) FROM customer_ledger_entries) AS customer_opening_rows;
SHOW TRIGGERS WHERE `Trigger` LIKE '%delete';  -- expect 7 rows (includes audit_logs, tax_transactions)

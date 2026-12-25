-- LIVE FIX: move one posted opening stock adjustment to another date (MySQL 8 / MariaDB).
-- BACK UP THE DATABASE FIRST. Run while nobody is billing: stock and journal protection
-- is switched off for the few seconds this takes.
-- Paste the whole file into phpMyAdmin (SQL tab) with the live database selected.

-- 0. PUT YOUR LIVE DATABASE NAME HERE (shown in the left sidebar of phpMyAdmin).
USE `PUT_LIVE_DATABASE_NAME_HERE`;

-- 1. SET THESE TWO. The number is shown after import and in the stock adjustment list.
SET @adj_no = 'ADJ-2026-000001';
SET @new_date = '2026-12-20';

SET @adj_id = NULL;
SET @old_date = NULL;
SELECT a.id, a.adjustment_date INTO @adj_id, @old_date
FROM stock_adjustments a
JOIN stock_adjustment_reasons r ON r.id = a.stock_adjustment_reason_id
WHERE a.adjustment_number = @adj_no AND a.status = 'posted' AND r.code = 'OPENING';

-- Must show one row. If it is empty, the number is wrong and nothing below changes anything.
SELECT @adj_id AS adjustment_id, @old_date AS old_date, @new_date AS new_date;

DROP TRIGGER IF EXISTS trg_stock_movements_no_update;
DROP TRIGGER IF EXISTS trg_journal_entries_before_update;
DROP TRIGGER IF EXISTS trg_journal_entry_lines_before_update;

START TRANSACTION;

UPDATE stock_layers l
JOIN stock_layer_entries e ON e.stock_layer_id = l.id
JOIN stock_movements m ON m.id = e.stock_movement_id
SET l.layer_date = @new_date
WHERE m.source_type = 'stock_adjustment' AND m.source_id = @adj_id AND l.layer_date = @old_date;

UPDATE stock_movements SET movement_date = @new_date
WHERE source_type = 'stock_adjustment' AND source_id = @adj_id;

UPDATE journal_entry_lines l
JOIN journal_entries j ON j.id = l.journal_entry_id
SET l.entry_date = @new_date
WHERE j.source_type = 'stock_adjustment' AND j.source_id = @adj_id;

UPDATE journal_entries j
JOIN accounting_periods p ON @new_date BETWEEN p.start_date AND p.end_date
SET j.entry_date = @new_date, j.accounting_period_id = p.id, j.financial_year_id = p.financial_year_id
WHERE j.source_type = 'stock_adjustment' AND j.source_id = @adj_id;

UPDATE stock_adjustments SET adjustment_date = @new_date WHERE id = @adj_id;

COMMIT;

-- 2. Protection back on. These MUST run, even if something above showed an error.
DELIMITER $$

CREATE TRIGGER trg_stock_movements_no_update BEFORE UPDATE ON stock_movements FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements is append-only and cannot be modified';
END$$

CREATE TRIGGER trg_journal_entries_before_update BEFORE UPDATE ON journal_entries FOR EACH ROW
BEGIN
    DECLARE v_debit DECIMAL(18,2);
    DECLARE v_credit DECIMAL(18,2);
    DECLARE v_lines INT;
    IF OLD.status IN ('posted', 'reversed') THEN
        IF NOT (NEW.entry_number <=> OLD.entry_number AND NEW.entry_date <=> OLD.entry_date
            AND NEW.accounting_period_id <=> OLD.accounting_period_id AND NEW.branch_id <=> OLD.branch_id
            AND NEW.total_debit <=> OLD.total_debit AND NEW.total_credit <=> OLD.total_credit
            AND NEW.source_type <=> OLD.source_type AND NEW.source_id <=> OLD.source_id
            AND NEW.source_event <=> OLD.source_event AND NEW.journal_source <=> OLD.journal_source
            AND NEW.narration <=> OLD.narration AND NEW.posted_at <=> OLD.posted_at
            AND NEW.posted_by <=> OLD.posted_by AND NEW.reversal_of_id <=> OLD.reversal_of_id) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; post a reversal instead';
        END IF;
        IF NOT ((OLD.status = 'posted' AND NEW.status IN ('posted', 'reversed')) OR (OLD.status = 'reversed' AND NEW.status = 'reversed')) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid journal entry status transition';
        END IF;
    END IF;
    IF OLD.status = 'draft' AND NEW.status = 'reversed' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A draft journal entry cannot be reversed';
    END IF;
    IF OLD.status = 'draft' AND NEW.status = 'posted' THEN
        SELECT COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0), COUNT(*)
          INTO v_debit, v_credit, v_lines
          FROM journal_entry_lines WHERE journal_entry_id = NEW.id;
        IF v_lines < 2 OR v_debit = 0 OR v_debit <> v_credit
            OR v_debit <> NEW.total_debit OR v_credit <> NEW.total_credit THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal entry is not balanced and cannot be posted';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_journal_entry_lines_before_update BEFORE UPDATE ON journal_entry_lines FOR EACH ROW
BEGIN
    DECLARE v_status VARCHAR(20);
    SELECT status INTO v_status FROM journal_entries WHERE id = OLD.journal_entry_id;
    IF v_status IS NULL OR v_status <> 'draft' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lines of a posted journal entry are immutable';
    END IF;
END$$

DELIMITER ;

-- 3. Check: the new date everywhere, and three triggers listed.
SELECT 'adjustment' AS what, adjustment_date AS dated, COUNT(*) AS row_count FROM stock_adjustments WHERE id = @adj_id GROUP BY adjustment_date
UNION ALL SELECT 'movements', movement_date, COUNT(*) FROM stock_movements WHERE source_type = 'stock_adjustment' AND source_id = @adj_id GROUP BY movement_date
UNION ALL SELECT 'journal', entry_date, COUNT(*) FROM journal_entries WHERE source_type = 'stock_adjustment' AND source_id = @adj_id GROUP BY entry_date;

SHOW TRIGGERS WHERE `Table` IN ('stock_movements', 'journal_entries', 'journal_entry_lines') AND `Event` = 'UPDATE';

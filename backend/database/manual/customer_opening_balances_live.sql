-- Customer opening balances (outstanding brought forward) - live DB.
-- Same result as: php artisan erp:customer-opening-balances (invoice + journal + customer ledger).
-- Dr amount => posted 'opening_balance' invoice + ledger debit. Cr amount => journal + ledger credit.
-- Customers that already have an opening balance are skipped, so re-running is safe.
-- BACKUP THE DB FIRST. Set @ob_date / @user_id below.
-- Source: 166 customers, net total 1256445.55.

SET @ob_date = '2026-12-15';
SET @user_id = NULL;   -- optional users.id recorded as poster
SET @currency = 'LKR'; -- must equal ERP_BASE_CURRENCY
SET @year = YEAR(@ob_date);

DROP TABLE IF EXISTS tmp_ob;
CREATE TABLE tmp_ob (
  code VARCHAR(30) NOT NULL PRIMARY KEY,
  amount DECIMAL(18,2) NOT NULL
);
INSERT INTO tmp_ob (code, amount) VALUES
  ('CUS-00002', 17117),
  ('CUS-00004', 16125),
  ('CUS-00006', 13000),
  ('CUS-00008', 9890),
  ('CUS-00012', 7400),
  ('CUS-00020', 3810),
  ('CUS-00024', 16465),
  ('CUS-00029', 18959),
  ('CUS-00037', 10000),
  ('CUS-00041', 7200),
  ('CUS-00042', 8480),
  ('CUS-00044', 2000),
  ('CUS-00047', 11885),
  ('CUS-00054', 3100),
  ('CUS-00055', 1600),
  ('CUS-00058', 8781.20),
  ('CUS-00059', 1300),
  ('CUS-00060', 4215),
  ('CUS-00065', 6260),
  ('CUS-00070', 4190),
  ('CUS-00075', 1453),
  ('CUS-00088', 1470),
  ('CUS-00090', 2660),
  ('CUS-00096', 13000),
  ('CUS-00101', 8980),
  ('CUS-00105', 3230),
  ('CUS-00109', 24324.20),
  ('CUS-00114', 5000),
  ('CUS-00116', 4900),
  ('CUS-00117', 12250),
  ('CUS-00121', 18908),
  ('CUS-00126', 23000),
  ('CUS-00128', 9000),
  ('CUS-00129', 8505),
  ('CUS-00130', 10529),
  ('CUS-00133', 4869),
  ('CUS-00136', 9000),
  ('CUS-00137', 3900),
  ('CUS-00138', 1000),
  ('CUS-00140', 8384),
  ('CUS-00141', 6000),
  ('CUS-00142', 900),
  ('CUS-00143', 9225),
  ('CUS-00144', 7513),
  ('CUS-00145', 9663),
  ('CUS-00147', 10962),
  ('CUS-00150', 6920),
  ('CUS-00165', 4000),
  ('CUS-00176', 4140),
  ('CUS-00181', 8478),
  ('CUS-00182', 1000),
  ('CUS-00191', 9700),
  ('CUS-00194', 4180),
  ('CUS-00195', 4000),
  ('CUS-00202', 5460),
  ('CUS-00205', 3000),
  ('CUS-00211', 10000),
  ('CUS-00213', 1185),
  ('CUS-00214', 3180),
  ('CUS-00218', 5000),
  ('CUS-00219', 9225),
  ('CUS-00220', 4560),
  ('CUS-00221', 13838),
  ('CUS-00223', 24900),
  ('CUS-00227', 1470),
  ('CUS-00230', 6640),
  ('CUS-00232', 15238),
  ('CUS-00234', 24975),
  ('CUS-00239', 8576),
  ('CUS-00243', 2570),
  ('CUS-00248', 7969),
  ('CUS-00254', 4020),
  ('CUS-00257', 6000),
  ('CUS-00260', 6000),
  ('CUS-00262', 7589),
  ('CUS-00263', 1280),
  ('CUS-00264', 9328.50),
  ('CUS-00265', 4869),
  ('CUS-00269', 6725),
  ('CUS-00271', 5539),
  ('CUS-00272', 13968),
  ('CUS-00280', 3300),
  ('CUS-00282', 1770),
  ('CUS-00286', 6090),
  ('CUS-00287', 1001),
  ('CUS-00289', 2000),
  ('CUS-00290', 5020),
  ('CUS-00292', 1000),
  ('CUS-00295', 4560),
  ('CUS-00296', 8778.60),
  ('CUS-00298', 15430),
  ('CUS-00299', 12000),
  ('CUS-00304', 5629),
  ('CUS-00306', 9000),
  ('CUS-00315', 7000),
  ('CUS-00317', 2490),
  ('CUS-00319', 18000),
  ('CUS-00326', 7600),
  ('CUS-00327', 2826),
  ('CUS-00330', 7200),
  ('CUS-00332', 6650),
  ('CUS-00342', 23011.80),
  ('CUS-00345', 23175),
  ('CUS-00348', 5669),
  ('CUS-00349', 7214),
  ('CUS-00351', 4680),
  ('CUS-00354', 11889),
  ('CUS-00365', 2513),
  ('CUS-00367', 3685),
  ('CUS-00370', 4225),
  ('CUS-00371', 4000),
  ('CUS-00372', 11400),
  ('CUS-00374', 3000),
  ('CUS-00379', 3655),
  ('CUS-00381', 14278.25),
  ('CUS-00383', 2130),
  ('CUS-00384', 12084),
  ('CUS-00385', 7828),
  ('CUS-00386', 4310),
  ('CUS-00387', 16345),
  ('CUS-00391', 12000),
  ('CUS-00395', 5840),
  ('CUS-00396', -3),
  ('CUS-00399', 6670),
  ('CUS-00402', 5940),
  ('CUS-00405', 4500),
  ('CUS-00406', 7368),
  ('CUS-00407', 11450),
  ('CUS-00410', 5000),
  ('CUS-00417', 3100),
  ('CUS-00421', 1640),
  ('CUS-00422', 650),
  ('CUS-00424', -670),
  ('CUS-00426', 26000),
  ('CUS-00428', 20453),
  ('CUS-00429', 4513),
  ('CUS-00431', 7200),
  ('CUS-00432', 10923),
  ('CUS-00434', 10032),
  ('CUS-00436', 7835),
  ('CUS-00447', 5740),
  ('CUS-00452', 5720),
  ('CUS-00453', 4750),
  ('CUS-00461', 11000),
  ('CUS-00462', 3750),
  ('CUS-00464', 3000),
  ('CUS-00465', 800),
  ('CUS-00467', 14827),
  ('CUS-00469', 1330),
  ('CUS-00471', 9620),
  ('CUS-00476', 18820),
  ('CUS-00480', 1900),
  ('CUS-00486', 5770),
  ('CUS-00490', 10000),
  ('CUS-00491', 1895),
  ('CUS-00492', 3460),
  ('CUS-00498', 8503),
  ('CUS-00499', 22761),
  ('CUS-00501', 2858),
  ('CUS-00502', 5000),
  ('CUS-00504', 3075),
  ('CUS-00508', 9275),
  ('CUS-00509', 7487),
  ('CUS-00511', 502),
  ('CUS-00512', 3000),
  ('CUS-00513', 2800);

START TRANSACTION;

DROP TABLE IF EXISTS tmp_ob_work;
CREATE TABLE tmp_ob_work AS
SELECT ROW_NUMBER() OVER (ORDER BY c.code) AS je_no,
       CASE WHEN t.amount > 0 THEN ROW_NUMBER() OVER (PARTITION BY (t.amount > 0) ORDER BY c.code) END AS ob_no,
       c.id AS customer_id, c.code, c.branch_id, c.default_sales_representative_id AS rep_id,
       c.sales_route_id, c.price_list_id, c.payment_term_id,
       t.amount, ABS(t.amount) AS abs_amount,
       CAST(NULL AS CHAR(40)) AS je_number, CAST(NULL AS CHAR(40)) AS ob_number
FROM tmp_ob t
JOIN customers c ON c.code = t.code
WHERE t.amount <> 0
  AND NOT EXISTS (SELECT 1 FROM sales_invoices i WHERE i.customer_id = c.id AND i.invoice_type = 'opening_balance' AND i.status <> 'reversed')
  AND NOT EXISTS (SELECT 1 FROM customer_ledger_entries l WHERE l.customer_id = c.id AND l.document_type = 'customer_opening_balance');

SELECT account_id INTO @ar_acc FROM account_mappings WHERE mapping_key = 'accounts_receivable';
SELECT account_id INTO @eq_acc FROM account_mappings WHERE mapping_key = 'opening_balance_equity';
SELECT id, financial_year_id INTO @period_id, @fy_id FROM accounting_periods
  WHERE start_date <= @ob_date AND end_date >= @ob_date AND status = 'open' LIMIT 1;

INSERT IGNORE INTO document_sequences (document_type, scope_key, branch_id, prefix, next_number, padding, created_at, updated_at)
VALUES ('journal_entry', CONCAT('Y', @year), NULL, 'JE', 1, 6, NOW(), NOW()),
       ('customer_opening_balance', CONCAT('Y', @year), NULL, 'OB', 1, 6, NOW(), NOW());
SELECT next_number INTO @je_start FROM document_sequences WHERE document_type = 'journal_entry' AND scope_key = CONCAT('Y', @year) FOR UPDATE;
SELECT next_number INTO @ob_start FROM document_sequences WHERE document_type = 'customer_opening_balance' AND scope_key = CONCAT('Y', @year) FOR UPDATE;

UPDATE tmp_ob_work SET
  je_number = CONCAT('JE-', @year, '-', LPAD(@je_start + je_no - 1, 6, '0')),
  ob_number = IF(ob_no IS NULL, NULL, CONCAT('OB-', @year, '-', LPAD(@ob_start + ob_no - 1, 6, '0')));

UPDATE document_sequences SET next_number = @je_start + (SELECT COUNT(*) FROM tmp_ob_work), updated_at = NOW()
  WHERE document_type = 'journal_entry' AND scope_key = CONCAT('Y', @year);
UPDATE document_sequences SET next_number = @ob_start + (SELECT COUNT(*) FROM tmp_ob_work WHERE ob_no IS NOT NULL), updated_at = NOW()
  WHERE document_type = 'customer_opening_balance' AND scope_key = CONCAT('Y', @year);

-- 1) Opening-balance invoices (debit balances only).
INSERT INTO sales_invoices (ulid, invoice_number, invoice_type, sale_type, branch_id, customer_id, sales_representative_id, sales_route_id,
  price_list_id, payment_term_id, invoice_date, due_date, currency_code, gross_total, net_total, grand_total, balance_due,
  payment_status, status, origin, notes, posted_at, posted_by, created_at, updated_at)
SELECT UPPER(LEFT(REPLACE(UUID(), '-', ''), 26)), ob_number, 'opening_balance', 'credit', branch_id, customer_id, rep_id, sales_route_id,
  price_list_id, payment_term_id, @ob_date, @ob_date, @currency, abs_amount, abs_amount, abs_amount, abs_amount,
  'unpaid', 'posted', 'import', 'Opening balance brought forward', NOW(), @user_id, NOW(), NOW()
FROM tmp_ob_work WHERE ob_no IS NOT NULL;

-- 2) Journals (draft first: the lines trigger only allows lines on drafts).
INSERT INTO journal_entries (ulid, entry_number, branch_id, financial_year_id, accounting_period_id, entry_date, journal_source,
  source_type, source_id, source_event, source_reference, narration, status, total_debit, total_credit, currency_code, exchange_rate, created_at, updated_at)
SELECT UPPER(LEFT(REPLACE(UUID(), '-', ''), 26)), w.je_number, w.branch_id, @fy_id, @period_id, @ob_date, 'opening_balance',
  IF(w.ob_no IS NULL, 'customer_opening_balance', 'sales_invoice'),
  IF(w.ob_no IS NULL, w.customer_id, i.id), 'posting', IF(w.ob_no IS NULL, w.code, w.ob_number),
  IF(w.ob_no IS NULL, CONCAT('Opening credit balance ', w.code), CONCAT('Opening balance ', w.ob_number)),
  'draft', w.abs_amount, w.abs_amount, @currency, 1, NOW(), NOW()
FROM tmp_ob_work w LEFT JOIN sales_invoices i ON i.invoice_number = w.ob_number;

-- 3) Journal lines, then post.
INSERT INTO journal_entry_lines (journal_entry_id, line_number, account_id, entry_date, debit, credit, description, branch_id, customer_id, created_at)
SELECT j.id, 1, IF(w.amount > 0, @ar_acc, @eq_acc), @ob_date, w.abs_amount, 0, j.narration, w.branch_id, IF(w.amount > 0, w.customer_id, NULL), NOW()
FROM tmp_ob_work w JOIN journal_entries j ON j.entry_number = w.je_number
UNION ALL
SELECT j.id, 2, IF(w.amount > 0, @eq_acc, @ar_acc), @ob_date, 0, w.abs_amount, j.narration, w.branch_id, IF(w.amount > 0, NULL, w.customer_id), NOW()
FROM tmp_ob_work w JOIN journal_entries j ON j.entry_number = w.je_number;

UPDATE journal_entries j JOIN tmp_ob_work w ON w.je_number = j.entry_number
SET j.status = 'posted', j.posted_at = NOW(), j.posted_by = @user_id;

-- 4) Customer ledger = the outstanding balance.
INSERT INTO customer_ledger_entries (customer_id, entry_date, document_type, document_id, document_number, debit, credit, journal_entry_id, sales_representative_id, description, created_at)
SELECT w.customer_id, @ob_date, 'sales_invoice', i.id, i.invoice_number, w.abs_amount, 0, j.id, w.rep_id, CONCAT('Opening balance ', i.invoice_number), NOW()
FROM tmp_ob_work w JOIN sales_invoices i ON i.invoice_number = w.ob_number JOIN journal_entries j ON j.entry_number = w.je_number
WHERE w.ob_no IS NOT NULL
UNION ALL
SELECT w.customer_id, @ob_date, 'customer_opening_balance', j.id, j.entry_number, 0, w.abs_amount, j.id, w.rep_id, 'Opening credit balance', NOW()
FROM tmp_ob_work w JOIN journal_entries j ON j.entry_number = w.je_number
WHERE w.ob_no IS NULL;

-- Check before COMMIT: customers matched (expect 166), net total (expect 1256445.55), no NULL ids.
SELECT COUNT(*) AS customers, SUM(amount) AS net_total FROM tmp_ob_work;
SELECT @ar_acc AS ar_account, @eq_acc AS equity_account, @period_id AS period_id;
SELECT code FROM tmp_ob WHERE code NOT IN (SELECT code FROM customers);  -- codes not found in live

COMMIT;   -- or ROLLBACK if a check looks wrong

DROP TABLE tmp_ob_work;
DROP TABLE tmp_ob;

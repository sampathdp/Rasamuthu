# Journal Posting Rules

These are the rules as implemented. Every entry is balanced, has a unique source, and carries dimensions (branch, customer, warehouse, cash/bank account, sales representative, vehicle, tax type) for analysis.

## Sales invoice: `SalesInvoiceService::post`

Source `('sales_invoice', id, 'posting')`, journal source `sales_invoice`, date = invoice date.

| Line | Dr | Cr | Amount |
|---|---|---|---|
| Receivable | accounts_receivable | | grand total (incl. tax) |
| Discounts | sales_discounts | | line + invoice discounts on chargeable lines |
| Revenue | | sales_revenue | gross amount of chargeable lines, net of tax when prices include tax |
| Output tax | | `tax_types.output_account_id`, one line per tax type | tax amount |
| Cost of sales | cost_of_goods_sold | | weighted-average cost of chargeable lines |
| Free issues | free_issue_expense | | weighted-average cost of free-issue lines |
| Inventory | | inventory account of the warehouse | total cost issued |
| Rounding | rounding_difference | (either side) | only when cent rounding leaves a difference |

The same transaction also:

- writes stock movements (`sales_issue`, negative quantity);
- writes a customer ledger debit;
- writes tax register rows (output);
- marks the invoice posted.

It checks:

- the invoice is still a draft (the row is locked);
- the customer may buy on credit (`CREDIT_NOT_ALLOWED`);
- the credit limit is not exceeded, counting open balance plus this invoice (`CREDIT_LIMIT_EXCEEDED`). The `sales.credit_limit.override` permission bypasses this check, and the override is audited;
- stock is available (`INSUFFICIENT_STOCK`), unless the warehouse allows negative stock.

**Reversal** (`reverse`): allowed only for posted invoices without allocations. It:

- reverses the journal (mirror entry);
- reverses the stock movements at their original cost;
- writes a customer ledger credit;
- writes negated tax rows.

## Customer receipt: `CustomerReceiptService::post`

Source `('customer_receipt', id, 'posting')`.

| Dr | Cr | Amount |
|---|---|---|
| GL account of each receiving `cash_bank_account` (one line per payment) | | payment amount |
| | accounts_receivable | receipt total |

The same transaction writes a customer ledger credit.

**Allocation** to invoices is a sub-ledger operation and needs no journal:

- invoices are locked in sorted order;
- an allocation cannot exceed the invoice balance or the unallocated receipt amount;
- `autoAllocate` settles the oldest open invoices first (FIFO by due date).

**Reversal** removes the allocations, restores invoice balances, mirrors the journal and writes a customer ledger debit.

## Expense: `ExpenseService::post`

The expense must be approved first (`EXPENSE_NOT_APPROVED`). Source `('expense', id, 'posting')`.

| Dr | Cr | Amount |
|---|---|---|
| `expense_categories.account_id` | | total amount |
| | paying cash/bank GL account, or accounts_payable when owed to a supplier | total amount |

Input VAT on expenses is **not split out yet**: the full amount is expensed. Recoverable input tax on expenses is planned.

## Stock adjustment: `StockAdjustmentService::post`

Source `('stock_adjustment', id, 'posting')`. Value = sum of movement costs (receipts at the entered cost, issues at weighted average).

| Direction | Dr | Cr |
|---|---|---|
| Increase (net positive value) | inventory account of warehouse | reason account (e.g. 3030 Opening Balance Equity, 4520 Inventory Gains) |
| Decrease (net negative value) | reason account (e.g. 6060 Damaged Stock, 6580 Adjustment Losses, 6050 Samples) | inventory account |

## Stock transfer: `StockTransferService::post`

Stock moves at exact cost (the source issue cost is inherited by the destination receipt). A journal is posted **only when the source and destination warehouses use different inventory accounts**: Dr destination inventory, Cr source inventory. Transfers between warehouses on the same account (for example main store to vehicle) need no journal.

## Manual journal: `JournalEntryController`

- Any balanced set of lines on accounts that allow manual entries.
- Control accounts are rejected (`ACCOUNT_MANUAL_POSTING_BLOCKED`), and so are inactive accounts.

## Planned rules (schema and mappings exist; services not implemented)

| Event | Dr | Cr |
|---|---|---|
| GRN | inventory | goods_received_not_invoiced |
| Purchase invoice | GRNI (received goods), input VAT | accounts_payable |
| Supplier payment | accounts_payable | cash/bank |
| Sales return (sellable) | sales_returns, output tax | accounts_receivable; plus Dr inventory, Cr COGS at original cost |
| Sales return (expired or damaged) | sales_returns, output tax | accounts_receivable; the goods enter the branch's damaged warehouse at zero cost, so their cost stays in COGS |
| Cheque deposit | bank | undeposited_cheques |
| Production (Phase 2) | WIP ← raw materials; finished goods ← WIP; variance | see Phase 2 design |
| Payroll (Phase 3) | salaries_expense | salaries_payable, EPF/ETF payable |

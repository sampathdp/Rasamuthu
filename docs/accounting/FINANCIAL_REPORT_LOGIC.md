# Financial Report Logic

All financial reports are built on one base query, `LedgerQuery::lines()`: journal lines of entries with status `posted` or `reversed` (drafts are excluded), joined to accounts and categories, optionally filtered by `journal_entry_lines.branch_id`. Reversed entries count because their mirror reversal entry is also counted, so the two net to zero. Amounts are summed in SQL as DECIMAL and formatted with `Decimal::money` (no floats).

## Trial balance: `GET /api/v1/accounting/reports/trial-balance`

Parameters: `date_to` (required), `date_from`, `branch_id`, `include_zero_balances`.

For each account, over lines dated on or before `date_to`:

- `opening = Σ(debit − credit)` for lines dated before `date_from` (zero when `date_from` is omitted);
- `period_debit` and `period_credit` = sums for lines dated from `date_from` onwards;
- `closing = opening + period_debit − period_credit`, shown as `closing_debit` or `closing_credit` by sign;
- `closing_balance` is signed by the account's normal balance.

`is_balanced` is true when Σ closing debit = Σ closing credit and Σ period debit = Σ period credit. Accounts with no activity and a zero balance are omitted unless requested.

## Profit & loss: `GET …/reports/profit-and-loss`

Parameters: `date_from`, `date_to` (required), `branch_id`.

- Revenue (income accounts) = Σ(credit − debit). Contra-revenue accounts (returns, discounts) are income accounts with debit balances, so they reduce revenue.
- Cost of sales and expenses = Σ(debit − credit).
- `gross_profit = revenue − cost_of_sales`; `net_profit = gross_profit − expenses`.

## Balance sheet: `GET …/reports/balance-sheet`

Parameters: `as_of` (required), `branch_id`.

- Assets = Σ(debit − credit); liabilities and equity = Σ(credit − debit), cumulative to `as_of`.
- `unappropriated_earnings` = cumulative net profit to `as_of` from all P&L accounts. Year-end closing is not implemented yet ([ADR-0012](../architecture/ADR/0012-unclosed-years-and-retained-earnings.md)).
- `total_equity = equity + unappropriated_earnings`; `is_balanced` ⇔ assets = liabilities + total equity.

## General ledger: `GET …/reports/general-ledger`

Parameters: `account_code`, `date_from`, `date_to`, `branch_id`.

- The opening balance is computed before `date_from`.
- Lines in the range are ordered by date and id, with a running balance from a SQL window function (`SUM(...) OVER (ORDER BY entry_date, id)`) in the account's normal-balance direction.
- Each line carries entry number, source reference and narration, so it traces to the document.

## Operational reports

| Report | Endpoint | Basis |
|---|---|---|
| Sales summary | `GET /api/v1/reports/sales-summary` (group by representative, customer, route, origin, day) | posted sales invoices |
| Receivables aging | `GET /api/v1/reports/receivables-aging` (as of date; current, 1–30, 31–60, 61–90, 90+ days past due) | open posted invoices by due date |
| Inventory reconciliation | `POST /api/v1/inventory/reconcile`, `erp:inventory-reconcile` | ledger vs projections vs GL ([INVENTORY_DESIGN.md](../inventory/INVENTORY_DESIGN.md)) |

## Verified by tests

- Trial balance totals and balance-sheet balance after postings (`JournalApiTest::test_financial_reports_balance_after_postings`).
- The general-ledger running balance.
- The receivables sub-ledger equals the control account after invoices, receipts and reversals (`SalesInvoicePostingTest`, `CustomerReceiptTest`).
- Every journal is balanced after each workflow (`assertAllJournalsBalanced`).

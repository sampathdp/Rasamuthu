# Accounting Design

## Principles

1. **Double entry, always.** Every financial event becomes a journal entry whose debits equal its credits. Reports are computed from journal lines, never from "sales minus expenses".
2. **One posting engine.** `JournalPostingService` is the only code that writes `journal_entries` / `journal_entry_lines`. Sales, receipts, expenses, stock adjustments and transfers build a `JournalEntryData` DTO and hand it over.
3. **Immutability.** Posted entries are never edited or deleted. A correction is a reversal (mirror entry) plus a new correct entry. This is enforced by the service and by database triggers ([ADR-0005](../architecture/ADR/0005-database-triggers-for-ledger-immutability.md)).
4. **Exactly once.** A business event is identified by `(source_type, source_id, source_event)`, which is UNIQUE in the database. Posting the same event twice raises `DUPLICATE_POSTING`.
5. **Periods.** A posting must fall into an open accounting period of an open financial year. The period row is share-locked during posting, and closing takes an exclusive lock, so a posting cannot slip into a period that is closing.
6. **Exact arithmetic.** All amounts are `BigDecimal` strings at scale 2; rounding is HALF_UP. `JournalLineData::debit()` / `credit()` round to 2 decimals. The service rejects lines with more precision, negative amounts, or lines that are both debit and credit.

## Chart of accounts

Structure: **category** (account type and normal balance) → **group** (hierarchical, `parent_id`) → **account**.

| Type | Normal balance | Statement |
|---|---|---|
| asset | debit | balance sheet |
| liability | credit | balance sheet |
| equity | credit | balance sheet |
| income | credit | profit & loss |
| cost_of_sales | debit | profit & loss |
| expense | debit | profit & loss |

`ReferenceDataSeeder` creates a starting chart for a Sri Lankan manufacturer/distributor: 57 accounts in 11 groups. Examples:

- cash in hand, petty cash, representative cash, bank, undeposited cheques;
- trade receivables, finished goods / raw material / packaging inventory, work in progress, VAT input;
- trade payables, GRNI, VAT output, SSCL payable, salaries/EPF/ETF payable;
- capital, retained earnings, opening balance equity;
- sales revenue, returns, discounts;
- COGS, wastage, production variance;
- fuel, vehicle repairs, commissions, free issues, damaged stock, rent, utilities, depreciation, bank charges.

Seeded accounts are editable. The seeder only inserts missing rows and never overwrites changes. **The final chart of accounts requires confirmation by the company's accountant.**

**Control accounts** (`is_control_account = true`, `allow_manual_entries = false`) are posted only by system workflows; manual journals cannot touch them. Seeded control accounts: Trade Receivables, inventories, WIP, VAT input/output, SSCL payable, Trade Payables, GRNI, salaries/EPF/ETF payable.

## Account mappings

Workflows never hard-code account codes. They ask `AccountResolver::idFor(AccountMappingKey::…)`, which reads `account_mappings`:

| Key | Default account |
|---|---|
| accounts_receivable | 1200 Trade Receivables |
| accounts_payable | 2010 Trade Payables |
| goods_received_not_invoiced | 2020 GRNI |
| inventory | 1300 Inventory: Finished Goods (overridable per warehouse or product category) |
| sales_revenue / sales_discounts / sales_returns | 4010 / 4030 / 4020 |
| cost_of_goods_sold | 5010 |
| free_issue_expense | 6050 Free Issues and Samples |
| inventory_adjustment / damaged_stock_expense | 6580 / 6060 |
| customer_advances / supplier_advances | 2040 / 1410 |
| opening_balance_equity / retained_earnings | 3030 / 3020 |
| rounding_difference | 6590 |
| undeposited_cheques | 1150 |
| work_in_progress / production_variance | 1330 / 5030 (Phase 2) |
| salaries_expense / salaries_payable | 6510 / 2120 (Phase 3) |

Tax accounts come from `tax_types.output_account_id` / `input_account_id` (VAT → 2100 / 1400, SSCL → 2110). Cash and bank come from `cash_bank_accounts.gl_account_id`.

## Journal lifecycle

```
             createDraft (manual only)        postDraft
   (none) ───────────────────────────► draft ───────────► posted ──reverse──► reversed
     │                                   │ deleteDraft                  │
     └──────────── post (system) ────────┼──────────────────────────────┘
                                         ▼                         reversal entry (posted,
                                      deleted                       reversal_of_id = original)
```

- System workflows call `post()` directly; it validates, numbers (`JE-YYYY-NNNNNN`), locks the period and writes everything in one transaction.
- Manual journals may be saved as drafts and posted later. Creating with `post: true` requires the `accounting.journals.post` permission.
- `reverse()` creates a mirror entry with debit and credit swapped:
  - its source is `('journal_entry', original id, 'reversal')`;
  - `reversal_of_id` is UNIQUE, so an entry can be reversed only once;
  - a reversal cannot itself be reversed;
  - a reason is mandatory, and the reversal date defaults to today (it must be in an open period).
- Every post and reversal writes an audit record and dispatches `JournalEntryPosted` / `JournalEntryReversed` after commit.

## Sub-ledgers

- **Receivables**: `customer_ledger_entries` (append-only) is written in the same transaction as the journal that hits Trade Receivables. Tests assert that the sub-ledger total equals the control account balance after invoices, receipts and reversals.
- **Payables**: `supplier_ledger_entries` exists (append-only); the purchasing workflows that write it are planned.

## Opening balances

`account_opening_balances` stages balances. They are posted as one `opening_balance` journal against 3030 Opening Balance Equity. Opening stock uses a stock adjustment with reason OPENING (Dr Inventory, Cr Opening Balance Equity), so stock and GL agree from day one. A dedicated opening-balance import service is planned.

## What requires business confirmation

- Final chart of accounts and account mappings.
- Financial year start month (`companies.financial_year_start_month`, default April).
- Whether cash sales should post directly to cash instead of through Trade Receivables. Currently every invoice goes through AR and is settled by a receipt; this keeps the customer statement complete.
- Free-issue accounting (currently cost to 6050 Free Issues expense; no revenue).

# Accounting Integration of Pricing, Discounts and Tax

**Phase:** 2.2 · Related: [JOURNAL_POSTING_RULES.md](JOURNAL_POSTING_RULES.md), [ACCOUNTING_DESIGN.md](ACCOUNTING_DESIGN.md), [TAX_DESIGN.md](../tax/TAX_DESIGN.md), [PRICING_DESIGN.md](../pricing/PRICING_DESIGN.md)

Phase 2.2 added price, discount and tax **configuration and validation**. It deliberately did **not** change how anything is posted. This document sets the boundary and records the changes that would need a business decision before they are made.

## What Phase 2.2 did not change

- `JournalService`, `JournalLineData`, account mappings and the posting rules in [JOURNAL_POSTING_RULES.md](JOURNAL_POSTING_RULES.md).
- `SalesInvoiceService::buildJournal`. The sales journal is the same, line for line:
  - debit receivables;
  - debit sales discounts;
  - credit revenue;
  - credit output tax for each tax type;
  - debit COGS, credit inventory;
  - debit free-issue expense.
- `TaxRecorder` and the `tax_transactions` register.
- Inventory valuation and stock posting.

The Phase 1 accounting tests still pass unchanged as part of the 205-test suite.

## What Phase 2.2 changed upstream of posting

| Change | Effect on the journal |
|---|---|
| Only **approved** tax rates are used. | None for existing data, because the migration marked existing rates as approved. A pending rate is never posted. |
| `TAX_RATE_NOT_CONFIGURED` for categories with `requires_tax_rate`. | The invoice is refused before it exists. Nothing is posted with a missing tax. |
| Rates cannot be backdated over existing documents, and the period of a used rate cannot be cut short. | A draft's tax cannot change between creation and posting (see the next section). |
| Inactive price records and lists no longer apply, and overlapping prices are refused. | The unit price on new invoices only. Posted invoices are never touched. |
| Discount limits. | Validation only. The amount, its spreading over lines and its account (`SalesDiscounts`) are as before. |
| Credit check moved to `CreditControlService`. | Same rule, same audit event (`credit_limit_overridden`). |

## Finding: posting recalculates the tax split

`buildJournal` does not read the net amount stored on the line when it splits revenue and discount. It calls `TaxCalculator::calculate()` again on the line's gross amount, at posting time, using the invoice date. The tax credit lines do come from the stored `sales_invoice_item_taxes`.

- **Before Phase 2.2**, a rate entered or changed between creating a draft and posting it could make the revenue split differ from the tax stored on the line.
- **After Phase 2.2** this cannot happen through the application:
  - a rate cannot be created, approved or re-dated over a period that contains non-cancelled invoices (drafts included) of that category (`TAX_PERIOD_HAS_DOCUMENTS`);
  - an approved rate's value cannot change;
  - a type's calculation settings are locked while drafts use it.
- **Recommended change, not made:** build revenue and discount from the stored line values (`gross_amount`, `net_amount`, `tax_amount`) instead of recalculating. This changes the journal engine for sales, so it is left for a separately approved change with its own tests.

## Items needing a decision before accounting changes

| # | Item | Current behaviour (kept) | Decision needed |
|---|---|---|---|
| 1 | Chart of accounts and account mappings | Mappings as configured in Phase 1. | Accountant to confirm the accounts used for revenue, discounts, output tax, free issues and COGS. |
| 2 | Discount presentation | Discounts are posted gross: revenue at the price excluding tax, with a separate debit to `SalesDiscounts`. | Confirm gross presentation, or switch to net revenue. |
| 3 | Free-issue accounting | Free-issue lines post their cost to `FreeIssueExpense`. They have no revenue and no tax. | Confirm. Also: does a free issue attract output tax (deemed supply)? Free-issue **schemes** (`free_issue_schemes`) are not implemented. |
| 4 | Tax on inclusive prices | Net = gross ÷ combined factor. The last component absorbs rounding. | Confirm the rounding convention and whether rounding is per line or per invoice. |
| 5 | VAT on an SSCL-inclusive value | Supported through `is_compound` and `calculation_order`. Nothing is configured. | Tax adviser to confirm. |
| 6 | Non-recoverable input tax | The schema has `expense_account_id`, but purchase posting is not built. | Decide when purchasing is built (out of scope here). |
| 7 | Price record on the invoice line | Lines store the price but not which price record it came from (`product_price_id`). | Whether to add it (a schema change to `sales_invoice_items`) for a full audit trail. |
| 8 | Recalculation at posting | See the finding above. | Approve the change to `buildJournal`. |
| 9 | Customer tax category | `customers.tax_category_id` exists but is not used. | Whether customer status (for example exempt institutions) overrides the product category, and how that is evidenced. |

None of these were decided in Phase 2.2. The system keeps its Phase 1 behaviour until they are confirmed.

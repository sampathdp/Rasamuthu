# Accounting and Inventory Integrity Audit

**Date:** 2026-12-13 · **Sources:**
- `backend/app/Modules/Accounting/Services/*`
- `backend/app/Modules/Inventory/Services/*`
- `SalesInvoiceService`, `CustomerReceiptService`, `ExpenseService`, `GoodsReceivedNoteService`
- the migrations
- `docs/accounting/*` and `docs/inventory/*`

Tests were read, not re-run (see [TESTING_AND_QA_REPORT.md](TESTING_AND_QA_REPORT.md)).

## 1. Verdict

The **posting engines are sound**:

- Journals are double-entry, balanced, period-locked and immutable.
- The stock ledger is append-only, priced at weighted average, locked against concurrent updates and reconciled to the GL.

Integrity is weak where **operational workflows are missing**: purchase invoices and payables, returns and credit notes, banking, and year-end. In those areas a real business event either cannot be recorded at all, or is recorded in an account that is never cleared.

## 2. Accounting engine

| Control | Status | Evidence |
|---|---|---|
| Double entry, balance check | ✅ | `JournalPostingService::validateLines`: `JOURNAL_NOT_BALANCED`, at least 2 lines, one-sided lines, 2-decimal precision, no negatives |
| Single posting entry point | ✅ | All modules call `JournalPostingService::post` |
| Duplicate posting guard | ✅ | `guardDuplicateSource`, plus a unique `(source_type, source_id, source_event)` mapped to `DUPLICATE_POSTING` |
| Period lock | ✅ | `AccountingPeriodService::lockOpenPeriodFor` takes a **shared** lock while posting. Closing takes an exclusive lock, so nothing can post into a period as it closes. |
| Period close and reopen | ✅ API | `POST accounting/periods/{id}/close` and `/reopen`. Audited. |
| Immutability | ✅ | Posted entries are protected by database triggers (`DatabaseGuards`). Corrections are made only by reversal. |
| Reversal | ✅ | `reverse()`: needs a reason, refuses to reverse twice or to reverse a reversal, and posts on the original date if that period is open, otherwise today |
| Manual-posting control | ✅ | `ACCOUNT_MANUAL_POSTING_BLOCKED` on system accounts |
| GL, TB, P&L, BS | ✅ API | `Accounting/Reports/*` |
| Financial year | ✅ | Monthly periods, must start on the 1st, no overlap |
| **Year-end closing** | ❌ | Missing. The balance sheet shows "unappropriated earnings". |
| **Opening balances** | ❌ | No import path for GL, stock or receivables at go-live |

### 2.1 Operational integration

| Workflow | Journal | Sub-ledger | Status and gaps |
|---|---|---|---|
| Sales invoice (posting) | Dr AR (grand total), Dr Sales discounts, Cr Revenue (gross ex-tax), Cr Output tax per type, Dr COGS or Free-issue expense, Cr Inventory, ± rounding (≤ 1.00) | Customer ledger debit, tax register | ✅ One transaction with stock. **ACC-02**, **ACC-03**, **ACC-07** |
| Sales invoice reversal | The original journal is reversed. Stock returns at the original cost. Customer ledger credited. Tax register negated. | ✅ | Only when no receipts or credits are allocated. Full reversal only (**ACC-05**). |
| Cancel draft invoice | None needed | — | ✅ Its number stays used (gap explained in the audit log) |
| GRN posting | Dr Inventory, Cr **GRNI clearing** | — | ◐ **ACC-01**: nothing ever clears GRNI. There is no posted-GRN reversal. |
| Customer receipt | Dr cash/bank per tender, Cr AR | Customer ledger credit, allocations | ✅ Reversal voids allocations and restores invoice balances |
| Expense | Dr expense category, Cr cash/bank or AP | — | ◐ **ACC-04**: input VAT not recovered |
| Stock adjustment | Dr/Cr inventory against the adjustment account | — | ✅ (`StockAdjustmentService`) |
| Stock transfer | Stock only. GL moves when warehouses map to different inventory accounts. | — | ✅ |
| Manual journal | User lines | — | ✅ |
| Sales returns, credit notes | — | — | ❌ Tables only |
| Purchase invoices, supplier payments, debit notes | — | — | ❌ Tables only |
| Bank deposits, cheques, bank reconciliation | — | — | ❌ Tables only |
| Tax payments and adjustments | — | — | ❌ Tables only |

### 2.2 Findings

| ID | Severity | Finding | Effect | Recommendation |
|---|---|---|---|---|
| ACC-01 | High | **GRNs credit GRNI clearing, and nothing clears it.** There are no purchase invoices or supplier payments. | Supplier balances do not exist. The clearing account grows forever. Payables are understated, and a reconciliation will flag it. | Build purchase invoices (Dr GRNI, Dr input tax, Cr AP) and supplier payments. Until then, record supplier settlements with manual journals and an agreed procedure. |
| ACC-02 | Medium | `SalesInvoiceService::buildJournal` **recalculates** the revenue/discount split through `TaxCalculator` at posting instead of using stored line values (already documented in `docs/accounting/ACCOUNTING_INTEGRATION.md`) | If configuration changed between draft and posting, revenue or discount can differ from the stored invoice. The rounding guard absorbs up to 1.00 silently. Above that, posting fails with `INVOICE_TOTALS_INCONSISTENT`. Phase 2.2 controls make drift unlikely. | Post from stored line values. Accounting-engine change, needs approval. |
| ACC-03 | Medium | **Cash sales are posted as credit to AR and stay "unpaid"** until a receipt exists. Representatives cannot record receipts (mobile collections are blocked). | Outstanding and ageing reports overstate receivables. Cash in the rep's hand is not in the GL. | Decide (BD-09): either a cash sale auto-creates a receipt into the rep's cash account, or mobile collections ship together with cash sales. |
| ACC-04 | Medium | Expenses post the full amount to the expense account. Input VAT is not split out. | Expenses overstated and VAT recoverable understated, *if* the business is VAT-registered | Needs a tax decision. Add input tax lines to `ExpenseService`. |
| ACC-05 | Medium | **No partial returns or credit notes.** The only correction is a full reversal, and only when nothing has been paid. | Real returns (damaged goods, part returns) cannot be recorded. An invoice with any payment cannot be corrected without first reversing the receipt. | Stage 4: sales returns and credit notes on the existing tables. |
| ACC-06 | Medium | No year-end closing and no opening-balance import | Cannot close FY 2026/27 or start with real balances | Stage 7 |
| ACC-07 | Medium | Free issues: cost goes to the free-issue expense with **no output-tax treatment**, and the flag is client-controlled (SEC-02) | Possible tax under-declaration; give-away risk | Decision BD-10 plus SEC-02 fix |
| ACC-08 | Medium | Offline invoices whose date falls in a **closed period**, or whose credit check fails at sync, are **rejected permanently** (`BusinessRuleException` becomes `Rejected`) | Once invoices are printed offline, a sale the customer holds on paper may never reach the GL | Needed for Stage 1b (see INVOICE_NUMBERING_AUDIT §5) |
| ACC-09 | Low | Expense `post` and `approve` have no maker-checker rule. The same user can create and approve if they hold both permissions. | Weak segregation | Decide, then enforce as tax-rate approval does |
| ACC-10 | Low | Invoice `price_list_id` records "document list, otherwise customer list", not the list actually used. `product_price_id` is not stored. | Weaker audit trail for prices | Already raised in the Phase 2.2 report |

## 3. Inventory engine

| Control | Status | Evidence |
|---|---|---|
| Append-only stock ledger | ✅ | `stock_movements` protected by database triggers. `InventoryLedgerService` is "the ONLY component that changes stock". |
| Projections in the same transaction | ✅ | Balance and valuation rows updated with the ledger insert |
| Concurrency | ✅ | Rows locked `FOR UPDATE` in sorted order. Deadlocks become `409 CONCURRENCY_CONFLICT`. Parallel-issue test in `ConcurrencyTest`. |
| Weighted average cost | ✅ | Outbound priced at current WAC. Inbound changes WAC. |
| Negative stock | ✅ | Refused unless `warehouses.allow_negative_stock` (BD-14) |
| Reversals | ✅ | `reverseSource` returns stock at the original cost |
| Reconciliation | ✅ | `InventoryReconciliationService` checks ledger = projections = GL. Runs daily at 01:30 (`erp:inventory-reconcile`). `balanced` requires all three to agree. |
| GRN receipt | ✅ | Priced receipt |
| Invoice deduction | ✅ | At **posting**, not at draft. A draft does not reserve stock. |
| Adjustments | ✅ API | Draft, then post (`inventory.adjust.post`) |
| Transfers and vehicle loading | ✅ API | Create, then post |
| Stock counts | ❌ | Permission and tables exist, no workflow |
| Batch, expiry, FEFO | ❌ | `batch_id` accepted on web invoices, no picking logic |
| Reservations | ❌ | Not built. Overselling is still prevented at posting. |
| Valuation report | ◐ | Values on balances (cost permission). No as-at-date valuation report. |

**Can stock balances drift from the ledger?** Not through application code: every change goes through one service in one transaction, and a daily job proves it. Drift could only come from direct SQL against projection tables, which the reconciliation would detect. It cannot be ruled out for the production database until the job's output is monitored, and **no alerting on a failed reconciliation was found** (INV-01).

| ID | Severity | Finding | Recommendation |
|---|---|---|---|
| INV-01 | Medium | The daily reconciliation result is not surfaced: no UI and no alert | Alert or email on `balanced = false`. Add a reconciliation screen (Stage 4). |
| INV-02 | Medium | Vans cannot be loaded from the ERP (transfers are API only) | Stage 4 transfer UI. This is a prerequisite for real van sales. |
| INV-03 | Medium | A posted GRN cannot be reversed | Add a GRN reversal through `reverseSource` plus the journal reversal. Refuse it if the stock has already been consumed below the received quantity, or decide the policy. |
| INV-04 | Low | No stock count workflow | Stage 4 |
| INV-05 | Low | An offline sale with insufficient van stock at sync is rejected permanently (same issue as ACC-08) | Stage 1b |

## 4. Business decisions found in this area

See [BUSINESS_DECISION_REGISTER.md](BUSINESS_DECISION_REGISTER.md): BD-06 (CoA and mappings), BD-07 (FY start), BD-08 (year-end), BD-09 (cash-sale treatment), BD-10 (free issue), BD-14 (negative stock), BD-T1 to BD-T3 (tax), BD-11 (discounts), BD-13 (credit), BD-15 (GRNI and purchasing process).

Defaults in code are **not** approvals:

- the 57-account CoA template;
- the April financial-year start;
- `allow_negative_stock = false`;
- the `INV-YYYY-NNNNNN` format;
- the tax types seeded without rates.

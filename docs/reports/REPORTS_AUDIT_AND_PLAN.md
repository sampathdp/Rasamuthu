# Reports & Analytics: audit and implementation plan

Date: 2026-12-20. Scope: `backend/` (Laravel 13) and `frontend/` (Next.js 16). The mobile app is not changed.

## 1. What already exists

| Report | API | Web screen |
|---|---|---|
| Sales summary (day, customer, representative, route, origin) | `GET reports/sales-summary` | Yes |
| Daily summary (sales, returns, collections of one day; cash split into same-day sales, old bills and advances, in total and per customer) | `GET reports/daily-summary` | No (mobile) |
| Item-wise sales | `GET reports/item-sales` | No (mobile) |
| Receivables ageing by customer | `GET reports/receivables-aging` | Partly (Customer Outstanding) |
| Trial balance, general ledger, profit and loss, balance sheet | `GET accounting/reports/*` | No |
| Cash book, bank book, daily cash summary | `GET accounting/reports/*` | Yes |
| Stock balances and movements, stock dashboard | `GET inventory/*` | Yes |

Reused as they are: all accounting report classes (they read posted journal lines only), the row-scope services (`InvoiceVisibility`, `ReceiptVisibility`, `CustomerVisibility`, `InventoryVisibility`), `BranchAccess`, `CostVisibility`, the credit decision rules in `CreditControlService`.

## 2. Findings that affect report figures

1. **Returned cheques stay inside "posted" receipts.** Returning a cheque does not change the receipt status, so the existing daily summary counts bounced cheques as collections. The new collection reports exclude them and show them separately.
2. **Invoice balances are current only.** `balance_due` is not kept by date. The existing ageing report accepts a past `as_of` date but uses today's balances. The new receivables reports are "as at today".
3. **Opening balances are not invoices.** They cannot be aged, and payments against them stay unallocated. The authoritative outstanding figure is the customer ledger balance.
4. **A reversed invoice disappears from its original period** in sales reports. In the ledger the reversal is dated on the original date only while that period is open, otherwise today. Sales reports and Profit and Loss can then differ for that period.
5. `reports.inventory.view` is defined but no report uses it yet.
6. No PDF or spreadsheet library is installed. PDF stays the browser print dialog. Excel files are written with PHP's `zip` extension, so no dependency is added.

## 3. Architecture

One report engine in `app/Modules/Reporting`, instead of one controller method, screen and export per report.

- A **report class** declares its key, title, description, date basis, permission, filters, columns and its query (or rows, for the accounting reports).
- A **filter object** validates input and applies the branch lock and representative scope on the server.
- A **runner** does sorting, pagination and totals in the database.
- **Export** streams CSV or XLSX from the same query with the same filters.
- Endpoints and every report with its permissions and filters: see [REPORTS_API.md](REPORTS_API.md). Existing endpoints are unchanged.
- Frontend: a dashboard at `/reports` and one generic screen `/reports/{group}/{key}` driven by the catalogue, with applied filters kept in the URL.

No new tables, no migrations and no new dependencies. The dashboard is cached for 60 seconds.

## 4. Definitions

| Term | Definition | Date basis |
|---|---|---|
| Invoiced total | `grand_total` of posted invoices | invoice date |
| Gross | quantity x unit price before discounts (includes tax where the price does) | invoice date |
| Discounts | line discounts plus invoice discount | invoice date |
| Returns | posted sales returns, shown separately | return date |
| Net sales | invoice `net_total` less return `net_total` (excluding tax), as in the existing sales summary | both |
| Posted collections | payment lines of posted receipts, less returned cheques | receipt date |
| Pending cheques | part of posted collections whose cheque is not cleared | receipt date |
| Outstanding | customer sub-ledger balance | today |
| Overdue | open invoice balances past their due date | today |
| Stock value | `inventory_valuations.total_value` (weighted average) | current |
| Financial statements | posted journal lines | accounting date |

Cancelled drafts and reversed documents are never in sales or collection totals. They appear only in the cancellation and reversal reports.

## 5. Permissions

| Group | Permission | Row scope |
|---|---|---|
| Sales | `reports.sales.view` | own invoices without `sales.invoices.view_all` |
| Collections | `collections.receipts.view` | own receipts without `collections.receipts.view_all` |
| Receivables | `reports.receivables.view` | own customers without `master_data.customers.view_all` |
| Inventory | `reports.inventory.view`; valuation also `inventory.costs.view` | own stock without `inventory.view_all` |
| Financial | `accounting.reports.view`; tax `tax.view`; expenses `expenses.view` | branch lock; own expenses without `expenses.view_all` |
| Representative performance | `reports.sales.view` and `sales.invoices.view_all` | branch lock |

## 6. Phases

A foundation, B sales, C collections, D receivables, E inventory and financial, F dashboard and representative performance, G tests and verification. Each phase has its own tests and the whole suite must stay green.

## 7. Not built without a business decision

- **Collection efficiency**: no approved definition.
- **Visit completion and customers visited**: the system records no visits. Route activity shows GPS points only and does not claim visits.
- **Historical (past-date) ageing and outstanding per invoice**: needs allocation history by business date.
- **Server-generated PDF**: needs a new dependency.

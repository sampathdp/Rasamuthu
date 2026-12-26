# Reports & Analytics: endpoints and reports

All endpoints are under `/api/v1`, need a signed-in user, and answer in the usual `{data, meta}` envelope.
Branch-locked users get their branch only; users without "view all" get their own records only,
whatever filter they send.

| Endpoint | What it returns |
| --- | --- |
| `GET reports/catalog` | The reports the user may open (key, group, title, filters, groupings) and the unavailable ones |
| `GET reports/filter-options` | Choices for the filter dropdowns, limited to what the user may see |
| `GET reports/dashboard` | KPI cards and chart series. Filters: `date_from`, `date_to`, `branch_id`, `sales_representative_id`. Kept for 60 seconds per user and filters |
| `GET reports/run/{key}` | Columns, one page of rows, totals of the whole filtered result, KPI cards, active filters |
| `GET reports/export/{key}?format=csv\|xlsx` | The whole filtered result as a file, with the same filters |
| `GET reports/daily-detail` | The Daily Sales Report: sales, discounts, collections (today's invoices, old invoices, opening balances, advances), returns, items, representatives, expenses and reversed documents of one day. Needs `reports.sales.view`. Filters: `date` (required), `branch_id`, `sales_representative_id`. The invoice list, collections and expenses are null without `sales.invoices.view`, `collections.receipts.view` and `expenses.view` |

`reports/run` also takes `page`, `per_page` (default 50, at most 5000), `sort` (a column key, `-` for
descending), `search` and, where listed, `group_by`. An unknown report is 404; a missing permission is 403.
There is no server-side PDF: the screen's "PDF / Print" uses the browser's print to PDF.

`period` means `date_from` and `date_to` (default: month to date). `as_of` means `date_to` only.
Record filters take the public id (`payment_method_id` takes the number, `account_code` the code).

## Reports

### Sales

| Key | Report | Permissions (all needed) | Date basis | Filters | Grouping |
| --- | --- | --- | --- | --- | --- |
| `sales-summary` | Sales summary | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type` | `day`, `week`, `month`, `quarter`, `year`, `representative`, `branch`, `route`, `customer`, `origin` |
| `daily-sales` | Daily sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type` |  |
| `monthly-sales` | Monthly sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type` |  |
| `sales-by-representative` | Representative-wise sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type` |  |
| `sales-by-customer` | Customer-wise sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type` |  |
| `sales-by-product` | Product-wise sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type`, `product_id`, `product_category_id` |  |
| `sales-by-category` | Category-wise sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type`, `product_id`, `product_category_id` |  |
| `sales-by-route` | Route-wise sales | `reports.sales.view` | Invoices by invoice date, returns by return date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `sale_type` |  |
| `invoice-register` | Invoice register | `reports.sales.view`, `sales.invoices.view` | Invoice date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `warehouse_id`, `sale_type`, `invoice_status`, `payment_status` |  |
| `sales-returns` | Sales returns and cancellations | `reports.sales.view` | Return date; accounting date of a reversal; day a draft was cancelled. | `period`, `branch_id`, `sales_representative_id`, `customer_id` |  |

### Collections

| Key | Report | Permissions (all needed) | Date basis | Filters | Grouping |
| --- | --- | --- | --- | --- | --- |
| `collection-summary` | Collection summary | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `payment_method_id`, `cash_bank_account_id` | `day`, `week`, `month`, `representative`, `branch`, `method`, `account` |
| `daily-collections` | Daily collections | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `payment_method_id`, `cash_bank_account_id` |  |
| `collections-by-representative` | Representative-wise collections | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `payment_method_id`, `cash_bank_account_id` |  |
| `collections-by-customer` | Customer-wise collections | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `payment_method_id`, `cash_bank_account_id` |  |
| `receipt-register` | Receipt register | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `payment_method_id`, `cash_bank_account_id`, `receipt_status` |  |
| `payment-methods` | Payment method analysis | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `payment_method_id`, `cash_bank_account_id` |  |
| `cheques` | Cheque monitoring | `collections.receipts.view`, `accounting.cheques.view` | Day the cheque was received. | `period`, `branch_id`, `sales_representative_id`, `customer_id`, `cheque_status` |  |
| `receipt-reversals` | Receipt reversals | `collections.receipts.view` | Accounting date of the reversal. | `period`, `branch_id`, `sales_representative_id`, `customer_id` |  |
| `unallocated-receipts` | Unallocated receipts | `collections.receipts.view` | Receipt date. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id` |  |

### Receivables

| Key | Report | Permissions (all needed) | Date basis | Filters | Grouping |
| --- | --- | --- | --- | --- | --- |
| `customer-outstanding` | Customer outstanding | `reports.receivables.view` | As at today. | `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id` |  |
| `receivables-ageing` | Receivables ageing | `reports.receivables.view` | As at today. | `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id` |  |
| `invoice-collection-status` | Invoice collection status | `reports.receivables.view` | Invoice date; balances as at today. | `period`, `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id`, `collection_status` |  |
| `credit-utilization` | Credit limit utilization | `reports.receivables.view` | As at today. | `branch_id`, `sales_representative_id`, `sales_route_id`, `customer_id`, `customer_category_id` |  |

### Inventory

| Key | Report | Permissions (all needed) | Date basis | Filters | Grouping |
| --- | --- | --- | --- | --- | --- |
| `stock-overview` | Stock overview | `reports.inventory.view` | Current stock. | `branch_id`, `warehouse_id`, `product_id`, `product_category_id` |  |
| `stock-movements` | Stock movements | `reports.inventory.view` | Movement date. | `period`, `branch_id`, `warehouse_id`, `product_id`, `product_category_id` |  |
| `stock-valuation` | Stock valuation | `reports.inventory.view`, `inventory.costs.view` | Current stock. | `branch_id`, `warehouse_id`, `product_id`, `product_category_id` |  |
| `low-stock` | Low stock | `reports.inventory.view` | Current stock. | `branch_id`, `warehouse_id`, `product_id`, `product_category_id` |  |
| `warehouse-stock` | Warehouse-wise stock | `reports.inventory.view` | Current stock. | `branch_id`, `warehouse_id`, `product_id`, `product_category_id` |  |

### Financial

| Key | Report | Permissions (all needed) | Date basis | Filters | Grouping |
| --- | --- | --- | --- | --- | --- |
| `profit-and-loss` | Profit and loss | `accounting.reports.view` | Accounting date of posted journals. | `period`, `branch_id` |  |
| `trial-balance` | Trial balance | `accounting.reports.view` | Accounting date of posted journals. | `period`, `branch_id` |  |
| `general-ledger` | General ledger | `accounting.reports.view` | Accounting date of posted journals. | `period`, `branch_id`, `account_code` |  |
| `balance-sheet` | Balance sheet | `accounting.reports.view` | Accounting date of posted journals. | `as_of`, `branch_id` |  |
| `tax-summary` | Tax summary | `tax.view` | Tax transaction date. | `period`, `branch_id` |  |
| `expenses` | Expense report | `expenses.view` | Expense date. | `period`, `branch_id`, `sales_representative_id`, `cash_bank_account_id` |  |

### Performance

| Key | Report | Permissions (all needed) | Date basis | Filters | Grouping |
| --- | --- | --- | --- | --- | --- |
| `representative-performance` | Representative performance | `reports.sales.view`, `sales.invoices.view_all`, `collections.receipts.view_all` | Invoice, return and receipt dates; outstanding as at today. | `period`, `branch_id`, `sales_representative_id` |  |
| `route-activity` | Route activity (GPS) | `gps.view` | Day the point was recorded. | `period`, `branch_id`, `sales_representative_id` |  |

## Not available

- **Collection efficiency**: No approved business definition of collection efficiency.
- **Customer visits**: The system records no customer visits. GPS points are not visits.

## Calculation definitions

- **Sales**: posted invoices less posted returns. Drafts, cancelled drafts and reversed invoices are left
  out. Invoices count on the invoice date, returns on the return date.
- **Gross sales**: before discounts, invoices only. **Discounts**: line plus invoice discounts.
- **Net sales**: excluding tax, after returns. **Cash/credit sales**: including tax, after returns.
- **Average invoice**: invoiced total including tax divided by invoices, before returns.
- **Posted collections**: payment lines of posted receipts, without returned cheques. Includes uncleared
  cheques, which are also shown on their own. Reversed receipts are never collections.
- **Outstanding**: customer ledger balance as at today, which agrees with Trade Receivables. It includes
  opening balances.
- **Overdue and ageing**: open invoices by days past the due date, as at today. Opening balances have no
  invoice, so they are not aged.
- **Available credit**: credit limit less outstanding, never below zero.
- **Stock value**: the weighted-average valuation held by the inventory module.
- **Financial statements**: the accounting module's own reports (posted journals only).
- **Tax summary**: posted tax transactions; reversals are negative rows and net off.
- **Expense report**: posted expense vouchers only, not every expense account movement.
- **Representative performance**: sales by the invoice's representative, collections by the receipt's,
  outstanding by the customer's current representative.
- **Route activity**: GPS points per representative per business day. Not visits.

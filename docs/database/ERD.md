# Entity Relationship Diagrams

These diagrams show the core relationships. Every column and foreign key is listed in [DATA_DICTIONARY.md](DATA_DICTIONARY.md).

## Organisation, identity and access

```mermaid
erDiagram
    companies ||--o{ branches : has
    companies ||--o{ financial_years : has
    financial_years ||--|{ accounting_periods : "12 periods"
    branches ||--o{ users : "default branch"
    users }o--o{ roles : role_user
    roles }o--o{ permissions : permission_role
    users ||--o{ personal_access_tokens : tokens
    personal_access_tokens }o--o| mobile_devices : "device token"
    users ||--o{ login_histories : attempts
    users ||--o{ audit_logs : actor
```

## General ledger

```mermaid
erDiagram
    account_categories ||--o{ account_groups : contains
    account_groups ||--o{ account_groups : parent
    account_groups ||--o{ accounts : contains
    account_mappings }o--|| accounts : "purpose → account"
    accounting_periods ||--o{ journal_entries : "posted in"
    branches ||--o{ journal_entries : branch
    journal_entries ||--|{ journal_entry_lines : lines
    journal_entries |o--o| journal_entries : "reversal_of"
    journal_entry_lines }o--|| accounts : account
    journal_entry_lines }o--o| customers : dimension
    journal_entry_lines }o--o| suppliers : dimension
    journal_entry_lines }o--o| warehouses : dimension
    journal_entry_lines }o--o| cash_bank_accounts : dimension
    journal_entry_lines }o--o| tax_types : dimension
```

## Products and inventory

```mermaid
erDiagram
    product_categories ||--o{ products : groups
    units_of_measure ||--o{ products : "base unit"
    products ||--o{ product_units : "alt units"
    price_lists ||--o{ product_prices : prices
    products ||--o{ product_prices : priced
    products |o--o{ discount_limits : "limit scope"
    customers |o--o{ discount_limits : "limit scope"
    customer_categories |o--o{ discount_limits : "limit scope"
    branches ||--o{ warehouses : owns
    vehicles |o--o| warehouses : "vehicle store"
    warehouses ||--|{ warehouse_locations : locations
    products ||--o{ inventory_batches : batches
    products ||--o{ stock_movements : ledger
    warehouses ||--o{ stock_movements : ledger
    stock_movements |o--o| stock_movements : reverses
    products ||--o{ inventory_balances : projection
    products ||--o{ inventory_valuations : projection
    stock_adjustments ||--|{ stock_adjustment_items : lines
    stock_adjustment_reasons ||--o{ stock_adjustments : reason
    stock_transfers ||--|{ stock_transfer_items : lines
```

## Sales, collections and receivables

```mermaid
erDiagram
    customers ||--o{ sales_invoices : billed
    sales_representatives ||--o{ sales_invoices : sold
    warehouses ||--o{ sales_invoices : "issued from"
    sales_invoices ||--|{ sales_invoice_items : lines
    sales_invoice_items ||--o{ sales_invoice_item_taxes : taxes
    tax_rates ||--o{ sales_invoice_item_taxes : "rate used"
    customers ||--o{ customer_receipts : pays
    customer_receipts ||--|{ customer_receipt_payments : "cash/cheque/transfer"
    customer_receipt_payments }o--|| cash_bank_accounts : "received into"
    customer_receipts ||--o{ customer_receipt_allocations : allocates
    customer_receipt_allocations }o--|| sales_invoices : settles
    customers ||--o{ customer_ledger_entries : "AR sub-ledger"
    mobile_devices |o--o{ sales_invoices : "mobile origin"
```

## Tax

```mermaid
erDiagram
    tax_types ||--o{ tax_rates : "effective-dated"
    tax_categories ||--o{ tax_rates : "per category"
    tax_types }o--o| accounts : "output / input / expense account"
    products }o--o| tax_categories : category
    tax_types ||--o{ tax_transactions : register
    tax_periods ||--o{ tax_transactions : period
```

## Mobile sync and GPS

```mermaid
erDiagram
    mobile_devices ||--o{ device_assignments : assigned
    sales_representatives ||--o{ device_assignments : uses
    mobile_devices ||--o{ sync_batches : sends
    sync_batches ||--o{ sync_transactions : items
    sync_transactions ||--o{ sync_errors : attempts
    mobile_devices ||--o{ gps_locations : points
    sales_representatives ||--o{ daily_sales_sessions : days
```

## Purchasing (schema implemented, services planned)

```mermaid
erDiagram
    suppliers ||--o{ purchase_orders : orders
    purchase_orders ||--|{ purchase_order_items : lines
    purchase_orders ||--o{ goods_received_notes : receipts
    goods_received_notes ||--|{ goods_received_note_items : lines
    suppliers ||--o{ purchase_invoices : bills
    purchase_invoices ||--|{ purchase_invoice_items : lines
    purchase_invoice_items ||--o{ purchase_invoice_item_taxes : "input tax"
    suppliers ||--o{ supplier_payments : paid
    supplier_payments ||--o{ supplier_payment_allocations : allocates
    suppliers ||--o{ supplier_ledger_entries : "AP sub-ledger"
```

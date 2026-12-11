# Phase 2.1 Master Data Audit

**Date:** 2026-12-11 · **Scope:** the master-data tables, models, migrations, routes, permissions and tests that existed before Phase 2.1, and the plan that Phase 2.1 follows.

The audit was done against the code, not the design documents. "Existing API endpoints" means routes in `backend/routes/api.php` before this phase.

## Summary of findings

- **Every master-data table already exists** in the Phase 1 migrations, with sensible constraints (unique codes, restrict-on-delete foreign keys, `credit_limit >= 0` CHECK). No table needs to be created. No relationship needs to be duplicated.
- **No master-data API existed.** The only way to create products, customers, warehouses and so on was seeders, factories or SQL. The existing write endpoints (sales invoices, stock documents, expenses) therefore accept internal integer ids for referenced master data (ADR-0002 "known gap").
- **Models were thin.** Most had no relationships. `customer_categories`, `sales_routes`, `vehicle_assignments`, the contact and address tables had no model at all.
- **Seven reference tables had no public ULID:** `product_categories`, `units_of_measure`, `tax_categories`, `customer_categories`, `payment_terms`, `price_lists`, `sales_routes`. A web write API can't reference them without exposing integer ids.
- **Permissions were coarse.** `master_data.view` and `master_data.manage` covered everything and no route used them. The requirements need credit control to be separate from customer editing, and products separate from customers.
- **No protection existed against deleting used master data at the application level.** Foreign keys stop hard deletes, but soft deletes (`deleted_at`) bypass foreign keys, so a soft-deleted product could still have stock and invoices.
- **A duplicate code under concurrency returned HTTP 500.** Validation (`unique:`) and the insert are not atomic. The losing request hit MySQL error 1062, which was rendered as `SERVER_ERROR`.

## Cross-cutting decisions (plan)

| Topic | Decision |
|---|---|
| Public identifiers | Add a `ulid` column (backfilled, unique, `HasPublicUlid`) to the seven reference tables. All new write APIs take ULIDs in `<name>_id` fields, the same convention mobile sync already uses (`customer_id` = customer ULID). |
| Existing endpoints | Unchanged. Sales invoice, stock document and expense endpoints keep their integer-id inputs. Migrating them is a separate, versioned change (see the completion report). |
| Status | Customers, suppliers, products, vehicles and representatives use the existing `status` varchar with a new `MasterDataStatus` enum (`active`, `inactive`). Branches, warehouses, categories and units use their existing `is_active` boolean. Values the sales service already checks (`'active'`) are unchanged. |
| Deletion | No hard deletes through the API. Products and product categories can be archived (soft delete) only when nothing references them. Units can be deleted only when nothing references them (the table has no `deleted_at`). Other entities are deactivated, never deleted. |
| Reference check | A generic `ReferenceGuard` reads the foreign keys that point at a table from `information_schema` and checks each one. It ignores foreign keys with `ON DELETE CASCADE` (owned child rows such as contacts). New tables are covered automatically. |
| Duplicates | Validation still reports `VALIDATION_FAILED` for a code that already exists. A duplicate that slips past validation under concurrency is mapped from MySQL 1062 to `409 DUPLICATE_RECORD` instead of 500. |
| Permissions | Replace `master_data.view` / `master_data.manage` with per-resource permissions under the existing `master_data.` module prefix. A migration carries existing role grants over, so customised roles keep their access. |
| Audit | Every create, update, status change, archive, credit change and assignment writes through `AuditLogger` inside the same transaction. Bank account numbers and NIC numbers are masked in audit values (last four characters kept), so changes stay visible without storing the full number. |
| Representative data scope | A user without `master_data.customers.view_all` sees only customers whose `default_sales_representative_id` is their own representative. This is the same rule `sales.invoices.view_all` applies to invoices. |

## Entities

### Branches

1. **Table and model:** `branches` / `Core\Models\Branch` (ULID, soft deletes, `is_active`, `is_head_office`).
2. **Relationships:** belongs to `companies`. Referenced by warehouses, vehicles, representatives, customers, sales routes, departments, users (`default_branch_id`) and every transaction.
3. **Migrations:** `2026_01_01_000100_create_organization_tables`.
4. **API endpoints:** none.
5. **Missing:** list, view, create, update, deactivate.
6. **Integrity concerns:** single company (ADR-0003), so `company_id` must come from the company row, never from the client. Nothing enforces a single head office.
7. **Enhancements:** CRUD without delete, under the existing `settings.manage` permission ("Manage company, branches and system settings"). Read access through a new `master_data.lookups.view`. Reject a second head office.

### Product categories

1. **Table and model:** `product_categories` / `Products\Models\ProductCategory` (soft deletes, `parent` relationship). No ULID, no description.
2. **Relationships:** self-referencing `parent_id`; optional revenue, COGS and inventory accounts; referenced by `products.product_category_id`.
3. **Migrations:** `2026_01_01_000600_create_product_tables`.
4. **API endpoints:** none.
5. **Missing:** CRUD, search, parent-child validation, description.
6. **Integrity concerns:** a parent change can create a cycle. The `inventory_account_id` is used by inventory reconciliation, so changing it changes the GL scope of the reconciliation. Soft delete bypasses the product foreign key.
7. **Enhancements:** add `ulid` and `description`. Detect cycles. Setting any account field also needs `accounting.accounts.manage`. Archive only when unreferenced.

### Units of measure

1. **Table and model:** `units_of_measure` / `Products\Models\UnitOfMeasure`. No ULID, no soft deletes.
2. **Relationships:** referenced by products (base, sales and purchase unit), `product_units`, `product_prices`, document lines and stock movements.
3. **Migrations:** `2026_01_01_000600_create_product_tables`.
4. **API endpoints:** none. Mobile sync refers to units by `code`.
5. **Missing:** CRUD, search.
6. **Integrity concerns:** `uom_category` and `ratio_to_category_base` drive generic conversions (`UnitConversionService`). Changing them after use would change how future quantities convert. Stored quantities are always in the base unit, so history itself would not change.
7. **Enhancements:** add `ulid` and `description`. Lock `uom_category`, `ratio_to_category_base` and `is_category_base` once the unit is referenced. Hard delete only when unreferenced. No conversion factors are invented: the seeded units and their ratios stay as they are, and new ratios come from the user.

### Products

1. **Table and model:** `products` / `Products\Models\Product` (ULID, user stamps, soft deletes, `ProductType` enum, `category`, `baseUnit`, `units`, `taxCategory`).
2. **Relationships:** category, base/sales/purchase units, tax category, `product_units` (cascade), `product_prices`, stock ledger, inventory projections, batches, all document lines.
3. **Migrations:** `2026_01_01_000600_create_product_tables`.
4. **API endpoints:** none.
5. **Missing:** create, update, view, list, search, filter, activate/deactivate, archive, alternative units.
6. **Integrity concerns:** quantities in `stock_movements`, `inventory_balances` and valuations are in the **base unit**. Changing `base_unit_id`, `is_stock_tracked` or `is_batch_tracked` after stock has moved would corrupt their meaning. `valuation_method` is fixed to weighted average (ADR-0006). Sales and purchase units must be convertible to the base unit, or `UnitConversionService` fails at posting time.
7. **Enhancements:** service-level locks on the three fields above once `stock_movements` exist. Validate that sales and purchase units are convertible. Manage `product_units` (user-supplied factors only). Archive only when unreferenced. `valuation_method` is read-only.

### Tax categories

1. **Table and model:** `tax_categories` / `Tax\Models\TaxCategory`. No ULID.
2. **Relationships:** `tax_rates`, products, customers, suppliers.
3. **Migrations:** `2026_01_01_000500_create_tax_configuration_tables`.
4. **API endpoints:** none.
5. **Missing:** a read endpoint so clients can pick a category by ULID.
6. **Integrity concerns:** rates are configuration that the accountant approves (ADR-0013). They are out of scope here.
7. **Enhancements:** add `ulid`. Add a read-only list. Maintaining categories and rates stays with the tax module (`tax.manage`), planned separately.

### Price lists and product prices

1. **Tables and models:** `price_lists` / `PriceList`, `product_prices` / `ProductPrice`. No ULID on price lists.
2. **Relationships:** currency; customer categories and customers reference price lists; prices reference product, unit and price list.
3. **Migrations:** `2026_01_01_000600_create_product_tables`.
4. **API endpoints:** none. `PriceResolver` reads them during invoicing.
5. **Missing:** price list read endpoint; price maintenance API.
6. **Integrity concerns:** prices are effective-dated. Editing a past price would change what re-pricing returns for old dates (posted invoices store their own prices, so they are not affected).
7. **Enhancements in 2.1:** add `ulid` and a read-only price list list, so customers can reference a price list. **Price maintenance is not part of 2.1**, because the prompt does not specify it and effective-dating rules (overlaps, approval) need business confirmation.

### Customers

1. **Table and model:** `customers` / `Customers\Models\Customer` (ULID, user stamps, soft deletes, no relationships). `customer_contacts`, `customer_addresses` and `customer_categories` had no model.
2. **Relationships:** branch, customer category, sales route, default representative, price list, payment term, tax category; contacts and addresses (cascade); invoices, receipts and `customer_ledger_entries` (append-only).
3. **Migrations:** `2026_01_01_000800_create_party_tables`.
4. **API endpoints:** none. Customers are referenced by integer id in the web sales API and by ULID in mobile sync.
5. **Missing:** CRUD, search, filter, status, contacts, billing/delivery addresses, transaction summary, representative scope.
6. **Integrity concerns:** credit fields drive credit control in `SalesInvoiceService`. They must be changed only by people allowed to change credit. `credit_limit >= 0` is enforced by a CHECK. Invoices do not snapshot customer names: they reference the customer row, so a rename shows on old invoice views, but no invoice or receipt row changes.
7. **Enhancements:** separate `master_data.customers.manage_credit` permission for `is_credit_allowed`, `credit_limit`, `credit_days` and `payment_term_id`. If credit is allowed, the limit and days must be given explicitly (no invented default terms). Replace-all contacts and addresses (no foreign key points at them). Read-only transaction summary from the AR sub-ledger. Representative row scope.

### Suppliers

1. **Table and model:** `suppliers` / `Suppliers\Models\Supplier` (ULID, user stamps, soft deletes). Contacts and addresses had no model.
2. **Relationships:** payment term, tax category, contacts, addresses, purchasing documents (tables only).
3. **Migrations:** `2026_01_01_000800_create_party_tables`.
4. **API endpoints:** none.
5. **Missing:** CRUD, search, filter, status, contacts, addresses.
6. **Integrity concerns:** bank account details are a payment-fraud target, so changes must be audited without leaking the full number. The table has **no supplier category column**.
7. **Enhancements:** CRUD with masked audit values for bank account numbers. Supplier category is not added: the table does not have one, and the prompt allows it only "if present". Purchasing and supplier payments stay out of scope.

### Warehouses

1. **Table and model:** `warehouses` / `Warehouses\Models\Warehouse` (ULID, `WarehouseType` enum, creates a `MAIN` location on create), `warehouse_locations`.
2. **Relationships:** branch, optional vehicle (unique, ADR-0011), optional inventory account, locations, every stock movement and projection.
3. **Migrations:** `2026_01_01_000900_create_inventory_tables`.
4. **API endpoints:** none. Stock document endpoints take integer warehouse ids.
5. **Missing:** CRUD, list, status.
6. **Integrity concerns:** `InventoryLedgerService` refuses movements in inactive warehouses and reads `allow_negative_stock`. Moving a warehouse with stock history to another branch, or changing its type or vehicle, would change the meaning of the history. Deactivating a warehouse that still holds stock would strand that stock.
7. **Enhancements:** a `vehicle` type requires a vehicle in the same branch; other types reject one. Branch, type and vehicle are locked once stock movements exist. Deactivation is refused while any balance is non-zero. `allow_negative_stock` changes are audited. Ledger services are not touched.

### Vehicles

1. **Table and model:** `vehicles` / `Vehicles\Models\Vehicle` (ULID, user stamps, soft deletes). `vehicle_assignments` had no model.
2. **Relationships:** branch; vehicle warehouse; assignment history to representative, route and driver name.
3. **Migrations:** `2026_01_01_000700_create_distribution_master_tables`.
4. **API endpoints:** none.
5. **Missing:** CRUD, search, status, assignment.
6. **Integrity concerns:** assignments are history (`assigned_from` / `assigned_to`, CHECK `assigned_to > assigned_from`). Only one assignment should be open at a time. `vehicle_type` and `ownership` have no agreed value list.
7. **Enhancements:** CRUD; assign and unassign endpoints that close the open assignment and open a new one in one transaction, under a row lock on the vehicle. `vehicle_type` and `ownership` stay free text until the business gives the lists. GPS is not touched.

### Sales routes and customer categories

1. **Tables:** `sales_routes`, `customer_categories`. No ULID and no model.
2. **Relationships:** customers; vehicle assignments (routes).
3. **Migrations:** `2026_01_01_000700_…`, `2026_01_01_000800_…`.
4. **API endpoints:** none.
5. **Missing:** read endpoints.
6. **Integrity concerns:** none new.
7. **Enhancements:** add `ulid`, models and read-only lists. Maintenance is not part of 2.1.

### Payment terms

1. **Table and model:** `payment_terms` / `MasterData\Models\PaymentTerm`. No ULID. Seeded reference values (CASH, CR7, CR14, CR30) are not changed.
2. **Relationships:** customers, suppliers.
3. **Migrations:** `2026_01_01_000800_create_party_tables`.
4. **API endpoints:** none.
5. **Missing:** read endpoint.
6. **Integrity concerns:** none new.
7. **Enhancements:** add `ulid` and a read-only list.

### Sales representatives

1. **Table and model:** `sales_representatives` / `Representatives\Models\SalesRepresentative` (ULID, user stamps, soft deletes, `user` relationship).
2. **Relationships:** branch, optional user (unique), devices (`device_assignments`), vehicle assignments, customers, invoices, receipts, GPS.
3. **Migrations:** `2026_01_01_000700_create_distribution_master_tables`.
4. **API endpoints:** none. Devices are assigned through `POST mobile/devices/{device}/approve` with an integer representative id.
5. **Missing:** CRUD, branch assignment, user link, status.
6. **Integrity concerns:** `DeviceService` lets a device assigned to a representative sync only for that representative's `user_id`. Relinking a representative to another user therefore moves device access, so it has to be audited and permission-guarded. A user can be linked to only one representative (unique).
7. **Enhancements:** CRUD with an explicit audit event for user and branch changes. The linked user must exist and must not be linked elsewhere. Device rules are unchanged.

## Out of scope for 2.1 (unchanged)

Purchasing, supplier payments, sales returns, price maintenance, tax category and rate maintenance, sales route maintenance, customer category maintenance, GPS, payroll, manufacturing and any frontend.

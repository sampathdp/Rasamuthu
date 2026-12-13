# Phase 2.1 Completion Report: Master Data Management

**Project:** Rasamuthu Integrated ERP · **Scope:** master data APIs and foundations (backend only) · **Date:** 2026-12-11
**Audit and plan:** [PHASE2_MASTER_DATA_AUDIT.md](PHASE2_MASTER_DATA_AUDIT.md) · **API reference:** [api/MASTER_DATA_API.md](api/MASTER_DATA_API.md)

## Summary

Phase 2.1 adds 67 authenticated, permission-guarded endpoints under `/api/v1/master-data`. They cover:

- branches;
- product categories, units of measure and products;
- customers (including credit terms and transaction references);
- suppliers;
- warehouses;
- vehicles (including assignment history);
- sales representatives;
- read-only lookups for tax categories, payment terms, price lists, customer categories and sales routes.

The phase reuses every existing master-data table. **No table was added and none was duplicated.** Two migrations were added. The first gives seven reference tables a public ULID and adds two description columns. The second is a data migration that splits the coarse master-data permissions.

**Verification on the isolated MySQL 8.4 test database (2026-12-11):**

- **140 tests and 844 assertions pass.** That is the 91 existing tests plus 49 new ones. The concurrency group passed in three consecutive runs.
- Larastan level 5 reports 0 errors.
- Pint passes.
- `migrate:fresh --seed`, `migrate:rollback --step=2`, a full `migrate:reset` and re-migration all run cleanly.
- The OpenAPI document and the schema documents were regenerated.

Purchasing, returns, payroll, manufacturing and the frontend were not touched. The accounting and inventory posting logic did not change.

## Existing functionality reused

| Reused | How |
|---|---|
| Tables `products`, `product_categories`, `units_of_measure`, `product_units`, `customers`, `customer_contacts`, `customer_addresses`, `suppliers`, `supplier_contacts`, `supplier_addresses`, `warehouses`, `warehouse_locations`, `vehicles`, `vehicle_assignments`, `sales_representatives`, `branches`, lookups | Used as they are. The only change is the `ulid` / `description` columns listed below |
| `HasPublicUlid`, `HasUserStamps`, `publicId()` macro | ULID route binding and `created_by` / `updated_by` on every new write |
| `ApiResponse` envelope, exception renderer, request ids, API log, `throttle:api`, `idempotent` middleware | All new endpoints; creates and vehicle assignment accept `Idempotency-Key` |
| `PermissionRegistry`, `AccessControlSeeder`, Gate integration, `can:` middleware | 21 new permissions; route-level checks |
| `AuditLogger` (append-only, triggers untouched) | Every master-data change is audited inside its transaction |
| `UnitConversionService` | Checks that sales and purchase units convert to the base unit before a product is saved |
| `CustomerLedgerService::balance` | Outstanding balance in the customer transaction summary |
| `Warehouse` model hook | Still creates the `MAIN` location for warehouses created through the API |
| `DeviceService` ownership rule | Unchanged. The representative API protects it (see Security) |
| Test infrastructure (`UsesSeededDatabase`, `BuildsErpFixtures`, `RunsConcurrentWorkers`, worker script) | Extended, not replaced |

## New functionality

| Area | What |
|---|---|
| Core | `ReferenceGuard`: finds which tables reference a row, using foreign keys read from `information_schema` and ignoring cascade-owned children. `ListQuery`: search, sort allowlist, pagination and boolean filters. `ResolvesPublicIds`: turns ULID inputs into internal ids and validates that a reference is usable. `PublicReference`: the nested `{id, code, name}` object. `BranchService`. MySQL error 1062 is now `409 DUPLICATE_RECORD` instead of 500 |
| Products | `ProductService`: create, update, activate/deactivate, archive, alternative units, and locks on the base unit and tracking flags once stock has moved. `ProductCategoryService`: hierarchy, cycle detection, archive. `UnitOfMeasureService`: single base unit per category, conversion fields locked once the unit is used, delete only when unused |
| Customers | `CustomerService` (contacts, billing/delivery addresses, credit terms under a row lock, transaction summary) and `CustomerVisibility` (representative row scope) |
| Suppliers | `SupplierService` (contacts, addresses, bank details with masked audit values) |
| Warehouses | `WarehouseService`: ADR-0011 vehicle rules; branch, type, vehicle and inventory account locked after stock history; no deactivation while stock is on hand; audited negative-stock policy changes |
| Vehicles | `VehicleService`: assignment history with at most one open assignment, under a row lock |
| Representatives | `SalesRepresentativeService`: user link, branch assignment, device-ownership protection |
| MasterData | `MasterDataStatus` enum, `LookupController`, shared contact and address validation |
| Models | New: `CustomerCategory`, `CustomerContact`, `CustomerAddress`, `SupplierContact`, `SupplierAddress`, `SalesRoute`, `VehicleAssignment`. Relationships added to `Product`, `ProductCategory`, `Customer`, `Supplier`, `Warehouse`, `Vehicle`, `SalesRepresentative` |
| Audit | `bank_account_number` and `nic_number` are masked to their last four characters in audit values |
| Factories | `SupplierFactory`, `VehicleFactory`, `SalesRepresentativeFactory` |

## Tables modified or added

**No tables added.** Modified:

| Table | Change |
|---|---|
| `product_categories` | + `ulid` CHAR(26) unique (backfilled), + `description` VARCHAR(500) NULL |
| `units_of_measure` | + `ulid` CHAR(26) unique (backfilled), + `description` VARCHAR(500) NULL |
| `tax_categories`, `customer_categories`, `payment_terms`, `price_lists`, `sales_routes` | + `ulid` CHAR(26) unique (backfilled) |
| `permissions` (data) | `master_data.view` and `master_data.manage` replaced by 21 `master_data.*` codes; role grants carried over |

`ReferenceDataSeeder` now adds a ULID automatically when it inserts into a table that has the column.

## Migrations created

1. `2026_12_11_000100_add_public_ids_to_master_reference_tables`: adds a nullable column, backfills every row, then makes it NOT NULL and UNIQUE. It has a working `down()`.
2. `2026_12_11_000200_split_master_data_permissions`: on an existing database, inserts the new permission codes. Roles that held `master_data.view` receive every new read permission, including `master_data.customers.view_all`, because before this phase nothing restricted customer visibility. Roles that held `master_data.manage` receive every new write permission **except** `master_data.customers.manage_credit`. The old codes are then deleted. On a fresh database it does nothing. Its `down()` restores the old codes and grants.

## API endpoints

67 routes under `/api/v1/master-data`, making 130 `/api/v1` routes in total. The full list with permissions, filters, examples and error codes is in [api/MASTER_DATA_API.md](api/MASTER_DATA_API.md).

| Resource | Endpoints |
|---|---|
| Branches | list, show, create, update, activate, deactivate |
| Lookups | tax categories, payment terms, price lists, customer categories, sales routes (read-only lists) |
| Product categories | list, show, create, update, activate, deactivate, archive |
| Units of measure | list, show, create, update, activate, deactivate, delete |
| Products | list, show, create, update, activate, deactivate, archive |
| Customers | list, show, create, update, credit terms, activate, deactivate, transaction summary |
| Suppliers | list, show, create, update, activate, deactivate |
| Warehouses | list, show, create, update, activate, deactivate |
| Vehicles | list, show, create, update, activate, deactivate, assignment history, assign, unassign |
| Sales representatives | list, show, create, update (branch and user link), activate, deactivate |

Existing endpoints are unchanged, so no existing contract breaks.

## Permissions

Added (naming follows the existing `module.resource.action` convention):

`master_data.lookups.view`; `master_data.products.view|create|update|deactivate`; `master_data.categories.manage`; `master_data.units.manage`; `master_data.customers.view|view_all|create|update|manage_credit`; `master_data.suppliers.view|create|update`; `master_data.warehouses.view|manage`; `master_data.vehicles.view|manage`; `master_data.representatives.view|manage`.

Removed: `master_data.view` and `master_data.manage`. No route had used them, and the migration carries their grants over.

Reused: `settings.manage` for branch changes. `accounting.accounts.manage` is also required to set posting accounts on categories and warehouses.

Total: 70 permissions (was 51).

### Proposed role-permission mapping (for business approval)

These are the default templates. They apply only when a role is first created. Existing roles keep their customised permissions.

| Role | Master-data permissions |
|---|---|
| administrator | all |
| accountant | every master-data read permission, including `customers.view_all` |
| sales_manager | every read permission, including `customers.view_all`; `customers.create`, `customers.update` |
| sales_representative | `lookups.view`, `products.view`, `customers.view` (own customers only), `warehouses.view` |
| storekeeper | `lookups.view`, `products.view`, `warehouses.view`, `vehicles.view` |
| purchasing_officer | `lookups.view`, `products.view|create|update`, `suppliers.view|create|update`, `warehouses.view` |
| viewer | every `.view` permission and `customers.view_all` |

Held by administrators only until the business decides otherwise:

- `customers.manage_credit`;
- `products.deactivate`;
- `categories.manage` and `units.manage`;
- `warehouses.manage`, `vehicles.manage` and `representatives.manage`;
- `settings.manage`, which covers branches.

## Tests and actual results

New test files: `tests/Feature/MasterData/*` (8 files, 47 tests) and `tests/Feature/Concurrency/MasterDataConcurrencyTest.php` (2 tests). A new fixture trait, `BuildsMasterDataFixtures`, supports them.

| Area | Covered by |
|---|---|
| CRUD and response shape (ULIDs only, no internal ids) | all MasterData tests |
| Validation errors, duplicate codes, barcodes and registration numbers | Product, Customer, Supplier, Vehicle, Unit tests |
| Unknown, archived or inactive ULID references | Product, Customer, Vehicle tests |
| Permission per action; view permission cannot write | every resource |
| Representative row scope (list, show, update, transactions, forced own representative) | `CustomerApiTest` |
| Pagination, search (wildcards escaped), filters, sort allowlist (`sort=id` → 422) | Product, Customer, Category, Vehicle, Representative tests |
| Historical record protection: base unit and tracking locks; warehouse branch, type and account locks; unit ratio locks; archive refused when referenced; customer changes leave the posted invoice row byte-identical; product changes leave stock movements unchanged | Product, Warehouse, Unit, Customer tests |
| Credit control: permission, explicit terms, negative limit rejected, old and new values audited | `CustomerApiTest` |
| Audit events and masking of bank account and NIC numbers | Supplier, Representative, Product, Customer, Vehicle tests |
| Device ownership after relinking a representative | `VehicleAndRepresentativeApiTest` |
| Unique-index race mapped to `409 DUPLICATE_RECORD` | `BranchAndLookupApiTest` |
| Permission migration carry-over; credit control never granted implicitly | `MasterDataPermissionsTest` |
| Concurrent creation: 8 processes, same customer code | exactly one row, 7 × `DUPLICATE_RECORD`, no orphan audit rows |
| Concurrent vehicle assignment: 6 processes | exactly one open assignment, no overlapping periods |

**Results (2026-12-11):**

| Check | Result |
|---|---|
| Full test suite | 140 tests, 844 assertions, 0 failures (≈ 88 s) |
| Concurrency group (4 Phase 1 + 2 new tests) | passed in 3 consecutive runs |
| Larastan level 5 | 0 errors |
| Pint | pass |

## OpenAPI changes

`docs/api/openapi.json` was regenerated with `php artisan scramble:export`. It now has 101 paths and 130 operations, up from 55 paths. The new paths are tagged `Master Data - …`. They include request schemas from the FormRequests, list query parameters, and 401/403/422/429 responses. [OPENAPI.md](api/OPENAPI.md) links to the new API reference. There are no OpenAPI contract tests (unchanged from Phase 1).

## Remaining limitations

- **Older write endpoints still take integer ids** for referenced master data: sales invoices, stock adjustments and transfers, expenses, receipts and device approval. The migration path is in [ADR-0002](architecture/ADR/0002-bigint-keys-and-public-ulids.md).
- **Not implemented:**
  - mobile master-data download endpoints;
  - price list and product price maintenance;
  - tax category and rate maintenance;
  - customer category and sales route maintenance (read-only lookups exist).
- **Codes are entered by the user.** No automatic numbering for customer, product or supplier codes, because prefixes and formats are not confirmed.
- **Invoices do not snapshot customer names.** This is the Phase 1 design. A rename therefore shows on old invoice views, although no invoice row changes.
- **The representative scope applies to the master-data customer endpoints only.** Sales invoice creation does not check whether the customer belongs to the caller's representative (Phase 1 behaviour, unchanged).
- **Deactivating a representative does not stop their user's mobile sync.** `DeviceService` was intentionally left unchanged. Block the user or the device for that.
- **Free-text fields.** `vehicle_type` and `ownership` accept lower-case words until the value lists are agreed. There is no supplier category, because the table has no such column.
- **Barcode uniqueness** is enforced within `products` and within `product_units`, not across the two tables.
- **Not modelled:** branch deactivation does not check for active warehouses or representatives in that branch, and nothing requires a vehicle and its assigned representative to be in the same branch.
- **Permission migration on an existing database** gives `master_data.customers.view_all` to every role that had `master_data.view`, including an existing `sales_representative` role. This preserves today's access, so review it after deployment.
- **Nothing has been deployed** to staging or production.

## Requires business confirmation

1. The role-permission mapping above, especially who may change customer credit terms and who may deactivate or archive products.
2. **Representative customer scope:** should representatives see only their assigned customers, or every customer on their route or branch?
3. **Credit terms:** how credit days relate to payment terms. Today both are stored independently and sales use `credit_days`.
4. **Code formats:** formats and prefixes for product, customer, supplier, vehicle and representative codes, and whether the system should generate them.
5. **Vehicles:** the value lists for `vehicle_type` and `ownership`, and whether a vehicle may be assigned to a representative of another branch.
6. **Warehouses:** the rules for deactivating a warehouse (currently refused while it holds stock), and the negative-stock policy per warehouse.
7. **Archiving:** whether a product that has only price history (no transactions) may be archived. Currently it may.
8. **Supplier categories:** whether they are needed. That would require a new column.
9. **Personal data:** retention and privacy rules for NIC numbers, phone numbers and customer GPS coordinates.
10. **Cash holding limits:** the values for representatives. They default to 0, and no value is assumed.

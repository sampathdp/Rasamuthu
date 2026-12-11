# Module Architecture

Each module under `backend/app/Modules/<Module>/` uses the same internal layout, with only the folders it needs:

```
Console/        artisan commands
Contracts/      interfaces other modules implement (e.g. SyncHandler)
Data/           immutable DTOs passed between modules (readonly classes)
Enums/          backed enums stored as varchar
Events/         domain events (dispatched after commit)
Exceptions/     module-specific BusinessRuleException subclasses
Handlers/       mobile sync handlers
Http/           Controllers, Requests, Resources (the only HTTP-aware code)
Models/         Eloquent models (no business logic beyond invariants)
Providers/      module service providers
Reports/        read-only query objects
Services/       business logic: the only place that writes business data
Support/        helpers (registries, value objects)
```

## Modules

| Module | Responsibility | Key services |
|---|---|---|
| Core | Schema macros, DB guards (CHECK/trigger helpers), `ReferenceGuard`, `Decimal`, `BusinessClock`, document numbering, API envelope, list-query conventions (`ListQuery`), ULID input resolution (`ResolvesPublicIds`), request-id / idempotency / API-log middleware, company & branches | `DocumentNumberService`, `BranchService` |
| Audit | Append-only audit log, sensitive-key redaction | `AuditLogger` |
| Identity | Users, login with lockout, tokens, password change, admin bootstrap command | `AuthenticationService`, `UserService` |
| AccessControl | Roles, permissions, Gate integration, permission cache | `PermissionResolver`, `RoleService` |
| Accounting | Chart of accounts, mappings, periods, journals, financial reports | `JournalPostingService`, `AccountingPeriodService`, `AccountResolver` |
| Tax | Tax types/categories/rates, calculation, tax register | `TaxCalculator`, `TaxRecorder` |
| Products | Products, categories, units and conversions, price lists | `ProductService`, `ProductCategoryService`, `UnitOfMeasureService`, `UnitConversionService`, `PriceResolver` |
| Warehouses | Warehouses (incl. vehicles) and locations | `WarehouseService` |
| Inventory | Stock ledger, projections, valuation, adjustments, transfers, reconciliation | `InventoryLedgerService`, `StockAdjustmentService`, `StockTransferService`, `InventoryReconciliationService` |
| Customers | Customers, contacts, addresses, credit terms, representative row scope | `CustomerService`, `CustomerVisibility` |
| Suppliers | Suppliers, contacts, addresses, bank details | `SupplierService` |
| Vehicles | Vehicles and assignment history | `VehicleService` |
| Representatives | Sales representatives (user link, branch), sales routes | `SalesRepresentativeService` |
| MasterData | Shared master-data status enum, payment terms, banks, read-only lookup endpoints | |
| Sales | Sales invoices (web and mobile), credit control, free issues | `SalesInvoiceService` |
| Collections | Customer receipts, allocation, AR sub-ledger | `CustomerReceiptService`, `CustomerLedgerService` |
| Expenses | Expense claims with approval and posting | `ExpenseService` |
| MobileSync | Devices, offline batch processing, handler registry | `DeviceService`, `SyncBatchProcessor` |
| GPS | GPS ingestion, route history, retention | `GpsIngestionService` |
| Reporting | Operational reports (sales summary, receivables aging) | |

Purchasing, Sales returns/credit notes, Banking (cheques, deposits, reconciliation) and Tax adjustments/payments have **tables only**. Their services are planned.

## Dependency rules

- Controllers call services of their own module. A controller may read models of other modules for lookups, but never writes them.
- A service may call services of other modules. For example, `SalesInvoiceService` calls `InventoryLedgerService`, `JournalPostingService`, `TaxCalculator`, `TaxRecorder` and `CustomerLedgerService`.
- No module writes another module's tables directly. The single-writer services listed in [ARCHITECTURE.md](ARCHITECTURE.md) are the only way in.
- Mobile sync handlers translate offline payloads (public ULIDs, unit codes) into the same service calls the web uses, so mobile and web share one implementation of every rule.

## Adding a module

1. Create `app/Modules/<Name>/…` using the layout above.
2. Add tables in a new migration using the schema macros (`publicId()`, `amount()`, `quantity()`, `unitCost()`, `postingStamps()` …).
3. Add permissions to `PermissionRegistry::all()` and run `php artisan db:seed --class=AccessControlSeeder`.
4. Register routes in `routes/api.php` under `/v1` with `can:<permission>`, plus `idempotent` on writes.
5. If the module posts to the ledger, add an `AccountMappingKey`, map it in `ReferenceDataSeeder`, and post through `JournalPostingService` with a unique `(source_type, source_id, source_event)`.
6. Add feature tests, then regenerate the docs (`php artisan erp:schema-docs`, `php artisan scramble:export --path=../docs/api/openapi.json`).

# Testing Guide

## Isolated test database

Tests run against a **dedicated database** `wellawaya_erp_test` on the local MySQL 8.4 server (port 3306), never the development or production database:

- `phpunit.xml` points `DB_*` at it and forces `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`.
- `Tests\TestCase` aborts if the database name does not end with `_test`.
- Each test class rebuilds the schema with `migrate:fresh`, so the test database holds no lasting data. Create it once (see the [Development Guide](../development/DEVELOPMENT_GUIDE.md#local-setup)).

```bash
cd backend
php artisan test --compact                      # full suite
php artisan test --compact tests/Feature/Accounting
php artisan test --compact --filter=test_reversal
php artisan test --compact --group=concurrency   # real parallel processes
```

## Strategies

| Trait | Use |
|---|---|
| `UsesSeededDatabase` | `RefreshDatabase` with production seeders run once per run; each test is wrapped in a rolled-back transaction |
| `BuildsErpFixtures` | Company, head-office branch, open financial year (FY from 2026-04-01), default price list; helpers for users with permissions, products with prices, warehouses, customers, opening stock, tax rates |
| `BuildsSalesFixtures` | Cash accounts, payment methods, draft invoices, ledger balance helpers, assertions that all journals balance and the AR sub-ledger equals the control account |
| `BuildsMasterDataFixtures` | ULID lookup by code, product categories, representatives (optionally linked to a user), vehicles, sales routes, `assertAudited()` |
| `RunsConcurrentWorkers` | Truncates and re-seeds before and after the test, then launches N PHP processes (`tests/Support/concurrency-worker.php`) that start at the same instant against the test database |

Factories: `UserFactory` (test-only password constant), `BranchFactory`, `AccountFactory`, `ProductFactory`, `WarehouseFactory`, `CustomerFactory`, `SupplierFactory`, `VehicleFactory`, `SalesRepresentativeFactory`.

## Coverage of mandatory areas

| Area | Tests |
|---|---|
| Authentication | `Identity/AuthenticationTest`: login, token expiry, uniform invalid-credential response, lockout, suspended users, logout revocation, password change revokes other tokens, no secrets in audit log |
| Authorization, roles, permissions | `Identity/AuthorizationTest`: registry ↔ DB, every route authenticated and permission-guarded, forbidden vs allowed, super admin bypass, inactive users denied, permission changes take effect immediately, role changes audited, audit history unalterable |
| Relationships and FK integrity | `Platform/DatabaseIntegrityTest`: InnoDB only, no FLOAT/DOUBLE, decimal precision per column type, all FKs indexed, referenced master data undeletable, CHECK constraints, append-only tables |
| Debit = credit, posting, reversal, duplicate prevention | `Accounting/JournalPostingTest`, `JournalApiTest`: balanced posting and numbering, unbalanced/invalid lines rejected, control accounts blocked for manual journals, duplicate event rejected, reversal mirror and once-only, posted rows immutable even through raw SQL, DB refuses to post an unbalanced entry, closed periods, no financial year |
| Financial reports | `JournalApiTest`: trial balance totals, P&L, balance sheet balances, GL running balance |
| Inventory movements and reconciliation | `Inventory/InventoryLedgerTest`, `StockDocumentsTest`: weighted average, last-unit residue cleared, negative stock blocked (or allowed per warehouse), duplicate source posting, reversal once, append-only, drift detection, GL vs stock difference, opening stock adjustment reconciles, transfers move exact value |
| Concurrent stock updates | `Concurrency/ConcurrencyTest`: 8 processes × 20 issues against 100 units, exactly 100 succeed |
| Invoice numbering under concurrency | `ConcurrencyTest`: 8 × 25 numbers, all unique and gap-free |
| Same document posted concurrently | `ConcurrencyTest`: 6 processes post one invoice, exactly one succeeds |
| Sales posting end to end | `Sales/SalesInvoicePostingTest`, `SalesApiTest`: AR / discounts / revenue / VAT / COGS / inventory amounts, sub-ledger = control, credit rules, free issues, reversal nets all accounts to zero, minimum price, rep-scoped listing |
| Payment allocation | `Sales/CustomerReceiptTest`: FIFO auto-allocation, over-allocation rejected, reversal restores balances |
| Idempotency | `Platform/IdempotencyTest`: replay, payload mismatch, failed requests release the key, in-progress 409, per-user scope, malformed keys |
| Mobile sync simulation | `MobileSync/MobileSyncTest` + `ConcurrencyTest`: server pricing, duplicate retries, id conflicts, partial batch failure without partial documents, device approval and ownership, GPS idempotency, parallel duplicate sync creates one invoice |
| Tax effective dates | `Tax/TaxCalculatorTest`: no seeded rates, effective-date selection, inclusive rounding, compound ordering, exempt/no category, overlapping periods, duplicate effective date rejected |
| API validation | `JournalApiTest`, `SalesApiTest`: field-level `VALIDATION_FAILED` envelope; business-rule codes |
| Decimal arithmetic | `Unit/DecimalTest` |
| Master data (Phase 2.1) | `MasterData/ProductApiTest`, `ProductCategoryAndUnitApiTest`, `CustomerApiTest`, `SupplierApiTest`, `WarehouseApiTest`, `VehicleAndRepresentativeApiTest`, `BranchAndLookupApiTest`, `MasterDataPermissionsTest`: CRUD, field validation, duplicate codes, unknown/inactive ULID references, per-action permissions, pagination/search/filter/sort allowlist, history locks (base unit, warehouse branch, unit ratios), archive refused when referenced, credit permission and explicit terms, representative row scope, device ownership, audit events and masking, 409 for unique-index races, permission migration |
| Pricing (Phase 2.2) | `Pricing/ProductPriceApiTest`, `PriceListApiTest`, `PriceResolutionTest`, `DiscountLimitTest`, `PricingPermissionsTest`: price create/update/deactivate, overlap rejection and supersede, used prices locked, posted invoice row byte-identical after a price change, price history, resolution order and each step outcome, inactive list/price never used, category list and fallback switches (off by default), ambiguous prices rejected, historical lookup, discount limits (percent, amount, strictest wins, no limit = unrestricted, override permission and audit, invoice refused over limit), permission per action |
| Tax configuration (Phase 2.2) | `Tax/TaxRateApprovalTest`, `TaxConfigurationApiTest`, `TaxCalculationPreviewTest`: pending rates never used, maker-checker and self-approval refused, accounts required before approval, overlap rejected, supersede closes predecessor only on approval, no backdating over documents, approved rate immutable, `requires_tax_rate` refuses documents with no rate, configuration status by date, calculation preview (exclusive, inclusive, compound, breakdown), type/category locks when in use. All rates are labelled synthetic fixtures |
| Commercial controls (Phase 2.2) | `Sales/CommercialControlsTest`: credit decision and override, credit days vs payment-term warning, product sale/purchase eligibility, missing price and missing tax rate block sale, configuration lists pending decisions |
| Pricing under concurrency | `Concurrency/PricingConcurrencyTest`: 6 processes create overlapping prices (exactly one row and one audit row, others `PRICE_PERIOD_OVERLAP`); superseding processes never leave overlapping active periods |
| Master data under concurrency | `Concurrency/MasterDataConcurrencyTest`: 8 processes create the same customer code (exactly one row, others `DUPLICATE_RECORD`, no orphan audit rows); 6 processes assign one vehicle (exactly one open assignment, no overlapping periods) |

Latest run (2026-12-11, after the goods received note API and the ULID references for the web client): **216 tests, 1319 assertions, all passing** (about 8 minutes on the local WAMP MySQL; each test class rebuilds the schema on disk). The concurrency group (8 tests) passed 3 consecutive repeated runs.

## Writing tests

- Prefer feature tests through services or HTTP. Use the fixture traits and do not hand-build reference data. The seeders already provide accounts, mappings, units, tax types, payment methods and reasons.
- Tax rates in tests are fixtures. Name them as such and never present them as law.
- Assert accounting outcomes with `ledgerBalance()`, `assertAllJournalsBalanced()` and `assertReceivablesSubledgerMatchesControlAccount()`.
- Tests that need committed data across processes use `RunsConcurrentWorkers` and must leave the database re-seeded (the trait does this).

## Static checks

```bash
vendor/bin/pint --format agent            # code style
php -d memory_limit=2G vendor/bin/phpstan analyse   # Larastan level 5: 0 errors
```

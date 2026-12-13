# Testing and QA Report

**Date:** 2026-12-13 · **Rule followed:** only non-mutating checks were run.

## 1. Checks executed in this audit

| Component | Command | Result | Safe because |
|---|---|---|---|
| Flutter | `flutter test` (Flutter 3.41.4, Dart 3.11.1) | **70 / 70 passed** ("All tests passed!") | Fake HTTP adapter (`test/support/fake_api.dart`) and temporary SQLite (`sqflite_common_ffi`). No network, no server. |
| Flutter | `flutter analyze` | **0 errors, 0 warnings**, 7 info lints (`use_null_aware_elements`, style) | Static |
| ERP web | `npx eslint src` | exit 0, no findings | Static |
| ERP web | `npx tsc --noEmit --incremental false` | exit 0 | Static, no output files |
| Backend | `vendor/bin/phpstan analyse` | **Did not run.** Composer platform check failed: local PHP **8.2.12**, project needs **≥ 8.3** (`composer.json`; CLAUDE.md says PHP 8.5). | Static |

The Flutter test count is 70, up from the 64 in `Mobile/docs/TESTING_REPORT.md`. The difference includes the uncommitted `test/features/invoices/receipt_layout_test.dart`.

## 2. Checks deliberately not executed

| Check | Why not |
|---|---|
| Backend PHPUnit suite | `phpunit.xml` points at MySQL `rasamuthu_erp_test`. The suite **migrates and seeds** that database on every run (`UsesSeededDatabase`), and the audit rules forbid running migrations. The local PHP version also cannot load Laravel 13. |
| Concurrency group | Spawns worker processes that write to the test database |
| `php artisan route:list`, `migrate:status` | Need PHP 8.3+, and boot the app against the configured `.env` database |
| Mobile on a device or emulator; printing; GPS in the field | Needs hardware, and the app would write to a backend |
| `next build` | Writes `.next/`. Typecheck and lint cover static correctness. |

**Backend results are therefore taken from the existing reports, not re-verified:**

- `docs/PHASE2_2_COMPLETION_REPORT.md` (2026-12-11): 205 tests, 1245 assertions, 0 failures; Larastan level 5, 0 errors; Pint passes.
- Later work added `RouteManagementTest`, `GpsMonitoringTest`, `RepresentativeDataSecurityTest` and `CompanySetupApiTest`. **A static count finds 254 test methods** in `backend/tests`. No pass or fail result exists in the repository for the current code.

## 3. Inventory of backend tests

| Area | Files |
|---|---|
| Accounting | `JournalPostingTest`, `JournalApiTest` |
| Concurrency | `ConcurrencyTest`, `MasterDataConcurrencyTest`, `PricingConcurrencyTest` (real multi-process, `tests/Support/concurrency-worker.php`) |
| Identity | `AuthenticationTest`, `AuthorizationTest` (every route authenticated and permission-guarded) |
| Inventory | `InventoryLedgerTest`, `StockDocumentsTest` |
| Master data | Company, Customer, Product, Category/Unit, Route management, Spreadsheet import, Supplier, Vehicle/Rep, Warehouse, Permissions |
| Mobile sync | `MobileSyncTest`, `GpsMonitoringTest` |
| Platform | `DatabaseIntegrityTest`, `IdempotencyTest` |
| Pricing | DiscountLimit, PriceList, PriceResolution, PricingPermissions, ProductPrice |
| Purchasing | `GoodsReceivedNoteApiTest` |
| Sales | CommercialControls, CustomerReceipt, RepresentativeDataSecurity, SalesApi, SalesInvoicePosting |
| Tax | TaxCalculationPreview, TaxCalculator, TaxConfigurationApi, TaxRateApproval |
| Unit | `DecimalTest` |

## 4. Coverage gaps

| Area | Gap | Priority |
|---|---|---|
| Backend security | No tests for SEC-02 to SEC-07 (free issue, customer and warehouse scope, web price override, receipt and expense IDOR, sync permission, device without representative). No generic "no cost keys in any rep-reachable response" test. | High |
| Backend expenses | One test only (`SalesApiTest::test_expense_requires_approval_before_posting_and_posts_a_balanced_journal`). No reject, permission or sync-handler tests found. | Medium |
| Backend contract | No OpenAPI contract tests | Medium |
| Backend CI | **The deploy workflow does not run PHPUnit, Larastan or Pint** (`.github/workflows/deploy.yml` runs `composer audit`; the frontend runs `npm audit` and build; mobile runs `flutter test`) | High |
| ERP web | **No automated tests at all**: no component, integration, form-validation or API-failure tests. No test runner is installed. | High |
| Flutter | No integration tests. No test for the forced password change. Printing is tested only at layout level. No physical-device GPS or printer test. No tests for offline drafting or number reservation, which do not exist yet. | Medium |
| Cross-app | No end-to-end test across ERP, API and app | Medium (Stage 10) |

## 5. Recommended test additions (with the stage that adds them)

1. **Stage 1:**
   - `RepresentativeDataSecurityTest` cases for receipts, expenses, web invoice price and representative, sync customer and warehouse scope, free issue, device without representative.
   - A route sweep for cost keys.
2. **Stage 1b:** number-block concurrency, reuse and revoke tests; a Flutter crash-safety test for number consumption.
3. **Stage 2 onward:** pick a frontend test runner (Vitest + Testing Library, or Playwright for E2E). This **needs dependency approval**. Start with the invoice editor, GRN editor and route assignment.
4. **Stage 10:** CI job running PHPUnit on MySQL 8.4 (service container), Larastan, Pint, eslint, tsc and flutter test on every push, before deploy.

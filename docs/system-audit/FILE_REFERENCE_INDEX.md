# File Reference Index

Paths are relative to the repository root. Each entry is the file to read first when working on that area.

## Project layout

| Component | Directory | Stack |
|---|---|---|
| Backend API | `backend/` | Laravel 13 (`laravel/framework ^13.17`), PHP ≥ 8.3, Sanctum 4, Scramble, MySQL 8.4, brick/math |
| ERP web | `frontend/` | Next.js 16.5.1, React 19.3.1, Tailwind 4, TypeScript 5, lucide-react. No test runner. |
| Mobile | `Mobile/` | Flutter 3.41.4 / Dart 3.11.1; Riverpod 2, go_router, dio, sqflite, flutter_secure_storage, geolocator, flutter_map, print_bluetooth_thermal, esc_pos_utils_plus |
| CI/CD | `.github/workflows/deploy.yml` | GitHub Actions → cPanel (FTP) |
| Docs | `docs/`, `Mobile/docs/`, `frontend/docs/` | — |

## Backend

| Area | Key files |
|---|---|
| Routes | `backend/routes/api.php` (all under `/api/v1`) |
| Bootstrap, scheduler, middleware aliases | `backend/bootstrap/app.php` |
| Rate limits | `backend/app/Providers/AppServiceProvider.php` |
| Business config | `backend/config/erp.php` (numbering, pricing switches, tax approval, sync caps, GPS retention, security) |
| Permissions and role templates | `backend/app/Modules/AccessControl/Support/PermissionRegistry.php`, `Services/PermissionResolver.php` |
| Auth | `backend/app/Modules/Identity/Services/AuthenticationService.php`, `UserService.php`, `Http/Controllers/AuthController.php`, `UserController.php`, `Http/Middleware/*` (password.changed) |
| Audit | `backend/app/Modules/Audit/Services/AuditLogger.php` |
| Core: numbering, idempotency, schema helpers | `backend/app/Modules/Core/Services/DocumentNumberService.php`, `Core/Http/Middleware/*`, `Core/Database/SchemaMacros.php`, `Core/Database/DatabaseGuards.php`, `Core/Support/CostVisibility.php`, `Core/Support/Decimal.php` |
| Accounting | `backend/app/Modules/Accounting/Services/JournalPostingService.php`, `AccountingPeriodService.php`, `AccountResolver.php`, `Reports/*` |
| Inventory | `backend/app/Modules/Inventory/Services/InventoryLedgerService.php`, `InventoryReconciliationService.php`, `StockAdjustmentService.php`, `StockTransferService.php` |
| Sales | `backend/app/Modules/Sales/Services/SalesInvoiceService.php`, `CreditControlService.php`, `InvoiceVisibility.php`, `Http/Controllers/SalesInvoiceController.php`, `CommercialController.php`, `Http/Requests/StoreSalesInvoiceRequest.php` |
| Collections | `backend/app/Modules/Collections/Services/CustomerReceiptService.php`, `CustomerLedgerService.php`, `Http/Controllers/CustomerReceiptController.php` |
| Expenses | `backend/app/Modules/Expenses/Services/ExpenseService.php`, `Http/Controllers/ExpenseController.php` |
| Purchasing | `backend/app/Modules/Purchasing/Services/GoodsReceivedNoteService.php` |
| Pricing | `backend/app/Modules/Pricing/Services/PriceResolutionService.php`, `DiscountPolicyService.php`, `ProductPriceService.php` |
| Tax | `backend/app/Modules/Tax/Services/*` (TaxCalculator, TaxRecorder, TaxRateService …) |
| Customers | `backend/app/Modules/Customers/Services/CustomerVisibility.php`, `CustomerService.php`, `CustomerImportService.php` |
| Mobile sync | `backend/app/Modules/MobileSync/Services/SyncBatchProcessor.php`, `DeviceService.php`, `Handlers/SalesInvoiceSyncHandler.php`, `CustomerReceiptSyncHandler.php`, `ExpenseSyncHandler.php`, `GpsPointsSyncHandler.php` |
| GPS | `backend/app/Modules/GPS/Services/GpsIngestionService.php`, `GpsMonitoringService.php`, `Http/Controllers/GpsController.php` |
| Distribution | `backend/app/Modules/Representatives/Http/Controllers/SalesRouteController.php` |
| Reports | `backend/app/Modules/Reporting/Reports/SalesSummaryReport.php`, `ReceivablesAgingReport` |
| Maintenance endpoint | `backend/public/ops.php` |
| Migrations | `backend/database/migrations/` (foundation `2026_01_01_*`, increments `2026_12_1*`) |
| Tests | `backend/tests/Feature/*`, `tests/Concerns/*` (fixtures), `tests/Support/concurrency-worker.php` |

## Key tables

| Domain | Tables |
|---|---|
| Identity | `users`, `roles`, `permissions`, `permission_role`, `role_user`, `personal_access_tokens`, `login_histories`, `audit_logs` |
| Accounting | `accounts`, `account_mappings`, `financial_years`, `accounting_periods`, `journal_entries`, `journal_entry_lines` |
| Inventory | `stock_movements`, `inventory_balances`, `supplier_ledger_entries`, `account_opening_balances`, `inventory_valuations`, `stock_adjustments`, `stock_transfers`, `inventory_batches`, `stock_counts` |
| Sales | `sales_invoices`, `sales_invoice_items`, `sales_invoice_item_taxes`, `sales_returns`, `customer_credit_notes` |
| Collections | `customer_receipts`, `customer_receipt_payments`, `customer_receipt_allocations`, `customer_ledger_entries`, `payment_methods`, `cash_bank_accounts`, `cheques` |
| Mobile | `mobile_devices`, `device_assignments`, `sync_batches`, `sync_transactions`, `sync_errors`, `gps_locations`, `daily_sales_sessions` |
| Distribution | `sales_routes`, `sales_route_schedules`, `customer_route_assignments`, `vehicles`, `vehicle_assignments`, `sales_representatives` |
| Pricing and tax | `price_lists`, `product_prices`, `discount_limits`, `tax_types`, `tax_categories`, `tax_rates`, `tax_transactions` |
| Numbering | `document_sequences` |

Table names are taken from the migrations and services. `docs/database/TABLE_CATALOG.md` is the authoritative list, generated from the schema.

## ERP web

| Area | Files |
|---|---|
| API proxy and session | `frontend/src/app/api/v1/[...path]/route.ts`, `src/app/api/session/route.ts`, `src/lib/server/backend.ts`, `src/proxy.ts` |
| API client and paths | `frontend/src/lib/api/client.ts`, `resources.ts` (`PATHS`), `query.ts`, `types.ts` |
| Navigation and permissions | `frontend/src/components/layout/nav.ts`, `src/lib/session.tsx` |
| Screens | `frontend/src/app/**/page.tsx` → `src/features/*` |
| Invoices | `frontend/src/features/invoices/invoice-editor.tsx`, `invoice-document.tsx`, `invoice-receipt.ts` (uncommitted) |
| GRN | `frontend/src/features/grn/*` |
| Routes and GPS | `frontend/src/features/routes/*`, `features/gps/gps-views.tsx`, `components/erp/gps-map.tsx` |
| Devices and APK | `frontend/src/features/devices/*`, `src/lib/mobile-release.ts` |

## Mobile

| Area | Files |
|---|---|
| Config | `Mobile/lib/core/config/app_config.dart` (`API_BASE_URL` dart-define) |
| API and sync | `Mobile/lib/core/api/api_client.dart`, `core/sync/sync_client.dart` |
| Storage | `Mobile/lib/core/storage/local_db.dart` (`outbox`, `gps_points`), `core/auth/secure_store.dart` |
| Auth and device | `Mobile/lib/features/authentication/*`, `core/device/device_identity.dart` |
| Invoices | `Mobile/lib/features/invoices/application/invoice_draft_controller.dart`, `data/invoice_outbox.dart`, `printing/*` (uncommitted) |
| GPS | `Mobile/lib/features/location/*` |
| Collections placeholder | `Mobile/lib/features/collections/presentation/collections_screen.dart` |
| Android | `Mobile/android/app/src/main/AndroidManifest.xml`, `android/app/build.gradle.kts` |
| Tests | `Mobile/test/**` |

## Existing documentation used

- `docs/COMPLETION_REPORT.md`
- `docs/PHASE2_1_COMPLETION_REPORT.md`
- `docs/PHASE2_2_COMPLETION_REPORT.md`
- `docs/PHASE2_2_IMPLEMENTATION_PLAN.md`
- `docs/PHASE2_MASTER_DATA_AUDIT.md`
- `docs/ROUTES_GPS_INVOICE_NUMBERING_PLAN.md`
- `docs/accounting/*`
- `docs/inventory/*`
- `docs/mobile/OFFLINE_SYNC_DESIGN.md`
- `docs/security/SECURITY.md`
- `docs/deployment/*`
- `Mobile/docs/MOBILE_BACKEND_API_AUDIT.md`
- `Mobile/docs/TESTING_REPORT.md`
- `frontend/docs/PROTOTYPE_IMPLEMENTATION_REPORT.md`

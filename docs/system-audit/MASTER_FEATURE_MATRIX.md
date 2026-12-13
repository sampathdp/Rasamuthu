# Master Feature Matrix

**Audit date:** 2026-12-13 · **Scope:** Laravel backend (`backend/`), ERP web (`frontend/`), Flutter app (`Mobile/`) · **Method:** source reading plus the safe checks listed in [TESTING_AND_QA_REPORT.md](TESTING_AND_QA_REPORT.md).

The project brief calls the system "Wellawaya ERP". The working tree is being renamed to **Rasamuthu ERP**: the Android package moves from `lk.codeplay.wellawaya_erp_mobile` to `lk.codeplay.rasamuthu_erp_mobile` (uncommitted). Both names refer to this codebase.

## How to read the statuses

| Status | Meaning in this audit |
|---|---|
| COMPLETE | The whole path exists: UI (where relevant), API, service, database. Automated tests exist for the backend side. **Backend tests were not re-run in this audit** (see the testing report), so the evidence is the test code plus the pass result recorded on 2026-12-11. The ERP web app has **no automated tests**: a web COMPLETE means the screen calls a real, tested API. It does not mean the UI is tested. |
| PARTIAL | Some layers exist, but the workflow is incomplete. |
| UI ONLY | A screen exists without a working backend path. **No feature was in this state.** Every web and mobile screen reads real API data. The mobile Collections screen is an honest "not available" notice, not a fake UI. |
| API ONLY | The backend works, but no usable screen exists. |
| MISSING | Not implemented. Tables may exist in the schema. |
| BLOCKED | Cannot be finished without a business decision or an external dependency. |
| NEEDS VERIFICATION | Code exists, but correctness could not be confirmed from source or safe tests. |

Risk: **H** high · **M** medium · **L** low. "Test" names the test class or file. Paths are relative to the repository root.

## Totals

| Area | COMPLETE | PARTIAL | UI ONLY | API ONLY | MISSING | BLOCKED | NEEDS VERIFICATION | Total |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Mobile app (§1) | 17 | 8 | 0 | 0 | 4 | 2 | 3 | 34 |
| ERP web (§2) | 26 | 3 | 0 | 5 | 2 | 0 | 0 | 36 |
| Backend without full UI (§3) | 2 | 3 | 0 | 12 | 11 | 0 | 0 | 28 |
| **All** | **45** | **14** | **0** | **17** | **17** | **2** | **3** | **98** |

These counts measure rows in this matrix, not percentages of the project. Rows vary a lot in size: "Year-end closing" and "App version shown" are one row each.

---

## 1. Mobile sales representative app

| # | Feature | Status | Existing implementation (files) | API / tables | Test evidence | Missing | Depends on | Risk | Next action |
|---|---|---|---|---|---|---|---|---|---|
| M1 | Login | COMPLETE | `Mobile/lib/features/authentication/*`, `backend/app/Modules/Identity/Services/AuthenticationService.php` | `POST auth/login`; `users`, `login_histories`, `personal_access_tokens` | `Mobile/test/features/session_test.dart`, `backend/tests/Feature/Identity/AuthenticationTest.php` | — | — | L | — |
| M2 | Change password (forced on admin-set password) | NEEDS VERIFICATION | `change_password_screen.dart`, route `/password`; backend `password.changed` middleware (commit 126fcc0) | `POST auth/change-password` | Backend: AuthenticationTest. **No mobile test** for the forced-change redirect. | Mobile test for the `PASSWORD_CHANGE_REQUIRED` flow | — | M | Add a widget test; check on a device |
| M3 | Device registration | COMPLETE | `core/device/device_identity.dart`, `DeviceService::register` | `POST mobile/devices`; `mobile_devices` | session_test, MobileSyncTest | — | — | L | — |
| M4 | Device approval status gate | COMPLETE | `device_gate_screen.dart` | `mobile_devices.status` | tracking_test, invoice_outbox_test (403 keeps the item pending) | — | — | L | — |
| M5 | Device blocking | PARTIAL | `DeviceService::block` deletes device-bound tokens | `POST mobile/devices/{id}/block` | MobileSyncTest | The server checks approval **only on `/mobile/sync`**. A pending device can still read customers, products and invoices through the normal API. | Stage 1 | M | Decide whether reads also need an active device (SEC-07) |
| M6 | Logout | COMPLETE | `auth_repository.dart` | `POST auth/logout` | session_test | — | — | L | — |
| M7 | Representative profile | PARTIAL | `more_screen.dart` shows user data | `GET auth/me` | session_test | `auth/me` has no linked representative, route, vehicle or device (MOBILE_BACKEND_API_AUDIT G1) | Backend API | L | Extend `auth/me` or add `mobile/me` |
| M8 | App version shown | NEEDS VERIFICATION | `PackageInfo` read in `device_identity.dart` and sent as `app_version` | `mobile_devices.app_version` | — | Not confirmed to be shown on the More screen | — | L | Check the More screen |
| M9 | Dashboard: sales and invoice figures | PARTIAL | `dashboard_providers.dart` adds up `GET sales/invoices` pages on the phone | `sales/invoices`, `master-data/customers` | screens_test (indirect) | No server dashboard endpoint. Cash invoices count as outstanding because the rep cannot record receipts. | M23 | M | Add a representative summary endpoint (Stage 8) |
| M10 | Dashboard: collections figure | MISSING | — | — | — | Needs a receipts list endpoint | B18 | M | Stage 8 |
| M11 | Assigned customers: list and search | COMPLETE | `customer_list_screen.dart`, `CustomerVisibility` | `GET master-data/customers` (row-scoped) | repositories_test, CustomerApiTest | — | — | L | — |
| M12 | Customer detail and outstanding | COMPLETE | `customer_detail_screen.dart` | `GET master-data/customers/{id}`, `/transactions` | repositories_test | — | — | L | — |
| M13 | Credit limit and credit check | COMPLETE (advisory) | `CreditControlService::evaluate` | `GET commercial/customers/{id}/credit-check` | CommercialControlsTest, invoice_draft_test | The final check happens at posting (server) | — | L | — |
| M14 | Customer's previous invoices and transactions | PARTIAL | Summary shows the latest invoice and receipt | `GET sales/invoices?customer_id=` | — | No per-customer statement or transaction history | — | L | Stage 8 |
| M15 | Products: list, search, category filter | COMPLETE | `product_list_screen.dart` | `GET master-data/products`, `product-categories` | repositories_test | — | — | L | — |
| M16 | Server price lookup | COMPLETE | `invoice_draft_controller.dart` | `GET pricing/price-lookup` | invoice_draft_test, PriceResolutionTest | — | — | L | — |
| M17 | Stock availability | COMPLETE (online only) | product detail, draft warning | `GET inventory/balances` (cost fields withheld) | repositories_test, RepresentativeDataSecurityTest | No offline copy | M34 | L | — |
| M18 | Discount validation | COMPLETE | draft controller | `POST pricing/discount-check` | invoice_draft_test, DiscountLimitTest | — | — | L | — |
| M19 | Product sales eligibility | COMPLETE | — | `GET commercial/products/{id}/eligibility` | CommercialControlsTest | — | — | L | — |
| M20 | Tax preview before submit | MISSING | Totals are only shown after sync | `tax/calculate` needs `tax.view`, which reps do not have | — | Preview endpoint (G7) | Stage 8 | M | `POST sales/invoices/preview` |
| M21 | Invoice create and submit (online) | COMPLETE | `invoice_create_screen.dart`, `SalesInvoiceSyncHandler` | `POST mobile/sync` (`sales_invoice`) | invoice_draft_test, invoice_outbox_test, MobileSyncTest | — | — | M (see SEC-02, SEC-03) | Stage 1 controls |
| M22 | Offline invoice drafting | PARTIAL | The outbox stores an invoice that could not be sent | `outbox` SQLite table | invoice_outbox_test | Drafting **needs the network**: price, discount and credit checks are live API calls, and nothing is cached on the phone. Only the *sending* works offline. | M34, Stage 1b | H | Stage 8 master-data cache |
| M23 | Sync idempotency and duplicate prevention | COMPLETE | `invoice_outbox.dart`, `SyncBatchProcessor` | `sync_transactions.client_transaction_id` UNIQUE, `sales_invoices.client_reference` UNIQUE | invoice_outbox_test, MobileSyncTest, ConcurrencyTest (parallel duplicate sync) | A duplicate acknowledgement has no `server_id` (G15). The app works around it. | — | L | Return the public id on duplicates |
| M24 | Failed or rejected sync recovery | PARTIAL | Rejected items are shown and can be discarded. Failed items are retried. | `sync_errors` | invoice_outbox_test | A rejected invoice (credit limit, stock, closed period) must be typed in again. That is unacceptable once invoices are printed offline. | Decision BD-03 | H | Stage 1b |
| M25 | Invoice history and detail | COMPLETE | `invoice_list_screen.dart`, `invoice_detail_screen.dart` | `GET sales/invoices`, `/{id}` (row-scoped) | repositories_test, RepresentativeDataSecurityTest | — | — | L | — |
| M26 | Invoice printing (Bluetooth ESC/POS 80 mm) | PARTIAL | `Mobile/lib/features/invoices/printing/*` (**uncommitted**) | — | `test/features/invoices/receipt_layout_test.dart` (layout only) | Prints only invoices that the **server** has already numbered. No offline print. Not checked on a physical printer. | BD-04, M27 | H | Commit; test on the chosen printer |
| M27 | Invoice number reservation | BLOCKED | Design only: `docs/ROUTES_GPS_INVOICE_NUMBERING_PLAN.md` §3 | Planned `invoice_number_blocks`, `reserved_invoice_numbers` | — | Everything | BD-01 to BD-05 | H | See [INVOICE_NUMBERING_AUDIT.md](INVOICE_NUMBERING_AUDIT.md) |
| M28 | GPS: permission, consent, notification, interval, start and stop | COMPLETE | `tracking_controller.dart`, `location_platform.dart`; foreground-service permissions in `AndroidManifest.xml`; no background location | — | tracking_test | — | — | M | — |
| M29 | GPS: local storage, batch upload, retry | COMPLETE | `gps_store.dart` (`gps_points` table), 200 points per upload | `POST mobile/sync` (`gps_points`), `gps_locations` | tracking_test, GpsMonitoringTest | — | — | L | — |
| M30 | GPS on a physical device (Doze, OEM battery savers) | NEEDS VERIFICATION | — | — | Emulator only (Mobile TESTING_REPORT) | Field test | — | M | Stage 8 field test |
| M31 | Own route history and map on the phone | PARTIAL | `location_screen.dart` uses `flutter_map` for points stored on the phone | `gps/*` needs `gps.view`, which reps do not have | — | Server history for the rep (G12) | — | L | Optional |
| M32 | Collections: receipt workflow | BLOCKED | Placeholder `collections_screen.dart`. The backend `CustomerReceiptSyncHandler` exists. | `customer_receipt` sync type | screens_test (placeholder) | No payment-method or cash/bank-account lookup API, no receipts list API, no mobile UI. Needs decisions on which accounts reps collect into (BD-12). | B18, B26 | H | Stage 6 + 8 together |
| M33 | Receipt attachments (deposit slips) | MISSING | — | `attachments` table exists | — | Upload API and storage policy | BD-12 | L | Stage 8 |
| M34 | Offline master-data cache | MISSING | SQLite holds only `outbox` and `gps_points` (`local_db.dart`) | — | — | Delta download APIs and a local cache | B28 | H | Stage 8 |

## 2. ERP web application

Every screen below loads real data through the Next.js proxy (`frontend/src/app/api/v1/[...path]/route.ts`). No screen uses mock data.

| # | Feature | Status | Files | API | Test evidence | Missing | Risk | Next action |
|---|---|---|---|---|---|---|---|---|
| W1 | Dashboard | PARTIAL | `features/dashboard/dashboard-view.tsx` | `reports/sales-summary`, `purchasing/grns`, `sales/invoices`, `inventory/balances`, `reports/receivables-aging` | none (frontend) | Totals are computed in the browser from **full product, customer and stock lists** (`fetchAll`), which will slow down as data grows. No GL figures. | M | Server summary endpoint |
| W2 | Customers: list, create, edit, activate, credit | COMPLETE | `features/customers/*` | `master-data/customers*` | CustomerApiTest | — | L | — |
| W3 | Customer spreadsheet import | COMPLETE | `components/erp/import-dialog.tsx` | `POST customers/import` | SpreadsheetImportApiTest | — | L | — |
| W4 | Products | COMPLETE | `features/products/*` | `master-data/products*` (+ `POST pricing/prices` from the product form) | ProductApiTest | — | L | — |
| W5 | Product spreadsheet import | COMPLETE | import-dialog | `POST products/import` | SpreadsheetImportApiTest | — | L | — |
| W6 | Product categories | COMPLETE | `app/categories`, `features/masters` | `product-categories*` | ProductCategoryAndUnitApiTest | — | L | — |
| W7 | Units of measure maintenance | API ONLY | Units are only *read* by the product form | `units-of-measure*` | ProductCategoryAndUnitApiTest | Maintenance screen | L | Stage 2 |
| W8 | Suppliers | COMPLETE | `app/suppliers` | `suppliers*` | SupplierApiTest | — | L | — |
| W9 | Warehouses | COMPLETE | `app/warehouses` | `warehouses*` | WarehouseApiTest | — | L | — |
| W10 | Vehicles (master) | COMPLETE | `features/masters/masters-views.tsx` | `vehicles*` | VehicleAndRepresentativeApiTest | — | L | — |
| W11 | Vehicle-to-rep assignment (`vehicle_assignments`) | API ONLY | The current assignment is shown read-only. Per-weekday vehicle planning is on the route schedule screen. | `POST vehicles/{id}/assign`, `/unassign` | VehicleAndRepresentativeApiTest | Assign and unassign UI | L | Stage 5 |
| W12 | Sales representatives | COMPLETE | `app/sales-reps` | `sales-representatives*` | VehicleAndRepresentativeApiTest | — | L | — |
| W13 | Stock overview | COMPLETE | `features/inventory/inventory-views.tsx` | `inventory/balances` | InventoryLedgerTest | — | L | — |
| W14 | Stock by warehouse | COMPLETE | same | same | same | — | L | — |
| W15 | Stock movements | COMPLETE | same | `inventory/movements` | InventoryLedgerTest | — | L | — |
| W16 | Stock adjustments | API ONLY | — | `POST inventory/adjustments`, `GET /{id}`, `/post` (**no list endpoint**) | StockDocumentsTest | List API and UI | M | Stage 4 |
| W17 | Stock transfers and vehicle loading | API ONLY | — | `POST inventory/transfers`, `GET /{id}`, `/post` (no list) | StockDocumentsTest | List API and UI | H (vans cannot be loaded from the ERP) | Stage 4 |
| W18 | Inventory reconciliation | API ONLY | Runs daily at 01:30 (`bootstrap/app.php`) | `POST inventory/reconcile` | InventoryLedgerTest | UI showing results | L | Stage 4 |
| W19 | GRN: create, edit, post, cancel | COMPLETE | `features/grn/*` | `purchasing/grns*` | GoodsReceivedNoteApiTest | Reversal of a *posted* GRN | M | Stage 4 |
| W20 | Purchase history | COMPLETE | `app/purchasing/history` | `GET purchasing/grns` | same | — | L | — |
| W21 | Supplier balances, purchase invoices, supplier payments | MISSING | Tables only (`2026_01_01_001200_create_purchasing_tables.php`) | — | — | All | H (the GRN clearing account is never settled) | Stage 6 |
| W22 | Sales invoice: create and post | COMPLETE | `features/invoices/invoice-editor.tsx` | `POST sales/invoices` | SalesApiTest, SalesInvoicePostingTest | — | M (SEC-04) | — |
| W23 | Sales invoice: cancel draft and reverse posted | COMPLETE | `components/erp/cancel-dialog.tsx` | `/cancel`, `/reverse` | SalesInvoicePostingTest | Partial returns and credit notes (B17) | M | — |
| W24 | Invoice history | COMPLETE | `invoice-history-view.tsx` | `GET sales/invoices` | SalesApiTest | — | L | — |
| W25 | Route management | COMPLETE | `features/routes/routes-view.tsx` | `distribution/routes*` | RouteManagementTest | — | L | — |
| W26 | Customer-to-route assignment and visit sequence | COMPLETE | `route-customers.tsx`, `assignment-views.tsx` | `routes/{id}/customers`, `/sequence` | RouteManagementTest | — | L | — |
| W27 | Rep and vehicle by weekday | COMPLETE | `app/distribution/schedules` | `routes/{id}/schedules`, `route-schedules` | RouteManagementTest | — | L | — |
| W28 | GPS latest position and history | COMPLETE | `features/gps/gps-views.tsx`, `components/erp/gps-map.tsx` | `gps/latest`, `gps/history` | GpsMonitoringTest | — | L | — |
| W29 | Mobile device approval and blocking | COMPLETE | `features/devices/devices-view.tsx` | `mobile/devices*` | MobileSyncTest | — | L | — |
| W30 | Customer outstanding (ageing) | COMPLETE | `features/reports/reports-views.tsx` | `reports/receivables-aging` | SalesApiTest | — | L | — |
| W31 | Financial overview | PARTIAL | reports-views | `reports/sales-summary` only | — | Not GL-based. The P&L and balance-sheet APIs exist but are unused. | M | Stage 7 |
| W32 | Receipt management | MISSING (UI) | — | `POST collections/receipts`, `GET /{id}`, `/reverse` (no list) | CustomerReceiptTest | List API, row scope, UI | H | Stage 6 |
| W33 | Business and branch settings | COMPLETE | `features/settings/settings-views.tsx` | `master-data/company`, `branches` | CompanySetupApiTest | — | L | — |
| W34 | User profile and change password | COMPLETE | same | `auth/me`, `auth/change-password` | AuthenticationTest | — | L | — |
| W35 | Android app download card | COMPLETE | `features/devices/mobile-app-card.tsx`, `lib/mobile-release.ts` | Static `latest.json` + APK published by `.github/workflows/deploy.yml` | — | — | L | — |
| W36 | APK version management | PARTIAL | Shows the latest build and its SHA-256 | — | — | No minimum-version enforcement, no in-app update prompt, no history | L | Stage 10 |

## 3. Backend capabilities without a complete frontend

| # | Capability | Status | Service / controller | DB | Accounting / inventory impact | Test evidence | Gap |
|---|---|---|---|---|---|---|---|
| B1 | Users: create, edit, reset password, assign roles | API ONLY | `Identity/Http/Controllers/UserController.php`, `UserService` | `users`, `role_user` | — | AuthenticationTest, AuthorizationTest | Admin UI |
| B2 | Roles and permissions (75 codes, 8 templates) | API ONLY | `AccessControl/*`, `PermissionRegistry` | `roles`, `permissions`, `permission_role` | — | AuthorizationTest, MasterDataPermissionsTest | UI; the business must approve the role matrix (BD-17) |
| B3 | Audit logs (append-only, triggers) | API ONLY | `Audit/*`, `AuditLogger` | `audit_logs` | — | DatabaseIntegrityTest | Viewer UI; retention policy |
| B4 | Chart of accounts | API ONLY | `AccountController` | `accounts`, `account_mappings` | Core | JournalApiTest | UI; the business must approve the CoA (BD-06) |
| B5 | Manual journals: draft, post, reverse | API ONLY | `JournalEntryController`, `JournalPostingService` | `journal_entries`, `journal_entry_lines` | Core | JournalPostingTest, JournalApiTest | UI |
| B6 | Financial years, close and reopen periods | API ONLY | `FinancialPeriodController`, `AccountingPeriodService` | `financial_years`, `accounting_periods` | Posting blocked in closed periods | JournalPostingTest | UI |
| B7 | Year-end closing | MISSING | — | — | The balance sheet shows unappropriated earnings | — | BD-08 |
| B8 | Trial balance, GL, P&L, balance sheet | API ONLY | `FinancialReportController`, `Accounting/Reports/*` | — | — | JournalApiTest | UI |
| B9 | Price lists and product prices | PARTIAL | `Pricing/*` | `price_lists`, `product_prices` | Invoice pricing | ProductPriceApiTest, PriceListApiTest | Only "set selling price" from the product form. No price-list UI. |
| B10 | Price history and price lookup | API ONLY | `ProductPriceController@history`, `PriceLookupController` | — | — | PriceResolutionTest | UI |
| B11 | Discount limits and override | API ONLY | `DiscountLimitController`, `DiscountPolicyService` | `discount_limits` | — | DiscountLimitTest | UI; limits (BD-11) |
| B12 | Price approval workflow | MISSING | — | — | — | — | Needs a decision |
| B13 | Tax types, categories, rates, maker-checker approval | API ONLY | `Tax/*` | `tax_types`, `tax_categories`, `tax_rates` | Output tax posting | TaxRateApprovalTest, TaxConfigurationApiTest | UI; rates (BD-T1) |
| B14 | Tax calculation and posting | COMPLETE | `TaxCalculator`, `TaxRecorder` | `sales_invoice_item_taxes`, `tax_transactions` | Output tax per type | TaxCalculatorTest, TaxCalculationPreviewTest | Posting recalculates the split (ACC-02) |
| B15 | Credit limits, check, override | PARTIAL | `CreditControlService` | `customers.credit_*` | Blocks posting | CommercialControlsTest | No override threshold; credit days vs payment terms open (BD-13) |
| B16 | Inventory valuation | PARTIAL | Balances carry value (cost permission) | `inventory_valuations` | — | InventoryLedgerTest | No valuation report or as-at-date valuation |
| B17 | Sales returns and credit notes | MISSING | Tables only | `sales_returns`, `customer_credit_notes` | Needed for partial returns | — | Stage 4 |
| B18 | Customer receipts: post, allocate, reverse | API ONLY | `CustomerReceiptController`, `CustomerReceiptService` | `customer_receipts`, `customer_receipt_payments`, `customer_receipt_allocations` | Dr cash/bank, Cr AR | CustomerReceiptTest | **No list endpoint, no row scope on `show`**, no UI |
| B19 | Expenses: create, approve, reject, post | API ONLY | `ExpenseController`, `ExpenseService` | `expenses`, `expense_categories` | Dr expense, Cr cash/AP; no input tax | One test: `SalesApiTest::test_expense_requires_approval_before_posting_and_posts_a_balanced_journal` | List endpoint, row scope, UI, tests |
| B20 | Sales summary and receivables ageing | COMPLETE | `Reporting/*` | — | — | SalesApiTest | — |
| B21 | Purchase invoices, supplier payments, AP | MISSING | Tables only | `purchase_invoices`, `supplier_payments` | GRN clearing never settled | — | Stage 6 |
| B22 | Banking: cheques, deposits, reconciliation | MISSING | Tables only (`2026_01_01_001000_create_banking_tables.php`) | — | — | — | Stage 6 |
| B23 | Stock counts | MISSING | Permission `inventory.count` exists | `stock_counts` | — | — | Stage 4 |
| B24 | Rep performance and inventory reports | MISSING | `reports.inventory.view` permission exists, no endpoint | — | — | — | Stage 9 |
| B25 | Opening balance import (GL, stock, AR) | MISSING | — | `account_opening_balances` (table only) | Needed for go-live | — | Stage 7 / 10 |
| B26 | Payment methods and cash/bank account lookups | MISSING | — | `payment_methods`, `cash_bank_accounts` | — | — | Stage 6 |
| B27 | Representative dashboard summary API | MISSING | — | — | — | — | Stage 8 |
| B28 | Master-data delta download for offline use | MISSING | — | — | — | — | Stage 8 |

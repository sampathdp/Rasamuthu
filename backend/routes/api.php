<?php

use App\Modules\AccessControl\Http\Controllers\RoleController;
use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Http\Controllers\FinancialPeriodController;
use App\Modules\Accounting\Http\Controllers\FinancialReportController;
use App\Modules\Accounting\Http\Controllers\JournalEntryController;
use App\Modules\Accounting\Http\Controllers\OpeningBalanceController;
use App\Modules\Audit\Http\Controllers\AuditLogController;
use App\Modules\Banking\Http\Controllers\BankDepositController;
use App\Modules\Banking\Http\Controllers\BankReconciliationController;
use App\Modules\Banking\Http\Controllers\ChequeController;
use App\Modules\Collections\Http\Controllers\CustomerReceiptController;
use App\Modules\Core\Http\Controllers\BranchController;
use App\Modules\Core\Http\Controllers\CompanyController;
use App\Modules\Customers\Http\Controllers\CustomerController;
use App\Modules\Expenses\Http\Controllers\ExpenseController;
use App\Modules\GPS\Http\Controllers\GpsController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\UserController;
use App\Modules\Inventory\Http\Controllers\InventoryController;
use App\Modules\Inventory\Http\Controllers\LoadingSheetController;
use App\Modules\Inventory\Http\Controllers\OpeningStockController;
use App\Modules\Inventory\Http\Controllers\StockAdjustmentController;
use App\Modules\Inventory\Http\Controllers\StockTransferController;
use App\Modules\MasterData\Http\Controllers\CashBankAccountController;
use App\Modules\MasterData\Http\Controllers\LookupController;
use App\Modules\MobileSync\Http\Controllers\MobileSyncController;
use App\Modules\Pricing\Http\Controllers\DiscountLimitController;
use App\Modules\Pricing\Http\Controllers\PriceListController;
use App\Modules\Pricing\Http\Controllers\PriceLookupController;
use App\Modules\Pricing\Http\Controllers\ProductPriceController;
use App\Modules\Production\Http\Controllers\ProductionEntryController;
use App\Modules\Products\Http\Controllers\ProductCategoryController;
use App\Modules\Products\Http\Controllers\ProductController;
use App\Modules\Products\Http\Controllers\UnitOfMeasureController;
use App\Modules\Purchasing\Http\Controllers\GoodsReceivedNoteController;
use App\Modules\Purchasing\Http\Controllers\PurchaseInvoiceController;
use App\Modules\Purchasing\Http\Controllers\SupplierPaymentController;
use App\Modules\Purchasing\Http\Controllers\SupplierStatementController;
use App\Modules\Reporting\Http\Controllers\AnalyticsController;
use App\Modules\Reporting\Http\Controllers\ReportController;
use App\Modules\Representatives\Http\Controllers\RepresentativeDayOffController;
use App\Modules\Representatives\Http\Controllers\SalesRepresentativeController;
use App\Modules\Representatives\Http\Controllers\SalesRouteController;
use App\Modules\Sales\Http\Controllers\CommercialController;
use App\Modules\Sales\Http\Controllers\SalesInvoiceController;
use App\Modules\Sales\Http\Controllers\SalesReturnController;
use App\Modules\Suppliers\Http\Controllers\SupplierController;
use App\Modules\Tax\Http\Controllers\TaxCategoryController;
use App\Modules\Tax\Http\Controllers\TaxConfigurationController;
use App\Modules\Tax\Http\Controllers\TaxRateController;
use App\Modules\Tax\Http\Controllers\TaxTypeController;
use App\Modules\Warehouses\Http\Controllers\WarehouseController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Every route is authorised on the server with "can:<permission>" (see
| PermissionRegistry). Write routes accept an Idempotency-Key header.
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/change-password', [AuthController::class, 'changePassword'])->name('auth.change-password');

        // Everything below is refused (PASSWORD_CHANGE_REQUIRED) until an administrator-set password is replaced.
        Route::middleware('password.changed')->group(function (): void {
            // Administration
            Route::get('users', [UserController::class, 'index'])->middleware('can:users.view')->name('users.index');
            Route::post('users', [UserController::class, 'store'])->middleware(['can:users.manage', 'idempotent'])->name('users.store');
            Route::get('users/{user}', [UserController::class, 'show'])->middleware('can:users.view')->name('users.show');
            Route::patch('users/{user}', [UserController::class, 'update'])->middleware('can:users.manage')->name('users.update');
            Route::put('users/{user}/roles', [UserController::class, 'syncRoles'])->middleware('can:roles.manage')->name('users.roles');
            Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware('can:users.manage')->name('users.reset-password');

            Route::get('roles', [RoleController::class, 'index'])->middleware('can:roles.view')->name('roles.index');
            Route::post('roles', [RoleController::class, 'store'])->middleware('can:roles.manage')->name('roles.store');
            Route::patch('roles/{role}', [RoleController::class, 'update'])->middleware('can:roles.manage')->name('roles.update');
            Route::get('permissions', [RoleController::class, 'permissions'])->middleware('can:roles.view')->name('permissions.index');

            Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('can:audit.view')->name('audit-logs.index');

            // Accounting
            Route::prefix('accounting')->name('accounting.')->group(function (): void {
                Route::get('accounts', [AccountController::class, 'index'])->middleware('can:accounting.accounts.view')->name('accounts.index');
                Route::post('accounts', [AccountController::class, 'store'])->middleware('can:accounting.accounts.manage')->name('accounts.store');
                Route::patch('accounts/{account}', [AccountController::class, 'update'])->middleware('can:accounting.accounts.manage')->name('accounts.update');

                Route::get('cash-bank-accounts', [CashBankAccountController::class, 'index'])->middleware('can:accounting.accounts.view')->name('cash-bank-accounts.index');
                Route::middleware('can:accounting.accounts.manage')->group(function (): void {
                    Route::get('cash-bank-accounts/options', [CashBankAccountController::class, 'options'])->name('cash-bank-accounts.options');
                    Route::post('cash-bank-accounts', [CashBankAccountController::class, 'store'])->middleware('idempotent')->name('cash-bank-accounts.store');
                    Route::patch('cash-bank-accounts/{cashBankAccount}', [CashBankAccountController::class, 'update'])->name('cash-bank-accounts.update');
                    Route::post('cash-bank-accounts/{cashBankAccount}/activate', [CashBankAccountController::class, 'activate'])->name('cash-bank-accounts.activate');
                    Route::post('cash-bank-accounts/{cashBankAccount}/deactivate', [CashBankAccountController::class, 'deactivate'])->name('cash-bank-accounts.deactivate');
                });
                Route::get('cash-bank-accounts/{cashBankAccount}', [CashBankAccountController::class, 'show'])->middleware('can:accounting.accounts.view')->name('cash-bank-accounts.show');

                Route::get('journal-entries', [JournalEntryController::class, 'index'])->middleware('can:accounting.journals.view')->name('journals.index');
                Route::post('journal-entries', [JournalEntryController::class, 'store'])->middleware(['can:accounting.journals.create', 'idempotent'])->name('journals.store');
                Route::get('journal-entries/{journalEntry}', [JournalEntryController::class, 'show'])->middleware('can:accounting.journals.view')->name('journals.show');
                Route::delete('journal-entries/{journalEntry}', [JournalEntryController::class, 'destroy'])->middleware('can:accounting.journals.create')->name('journals.destroy');
                Route::post('journal-entries/{journalEntry}/post', [JournalEntryController::class, 'post'])->middleware(['can:accounting.journals.post', 'idempotent'])->name('journals.post');
                Route::post('journal-entries/{journalEntry}/reverse', [JournalEntryController::class, 'reverse'])->middleware(['can:accounting.journals.reverse', 'idempotent'])->name('journals.reverse');

                Route::get('financial-years', [FinancialPeriodController::class, 'index'])->middleware('can:accounting.reports.view')->name('financial-years.index');
                Route::post('financial-years', [FinancialPeriodController::class, 'store'])->middleware('can:accounting.periods.manage')->name('financial-years.store');
                Route::post('periods/{period}/close', [FinancialPeriodController::class, 'close'])->middleware('can:accounting.periods.manage')->name('periods.close');
                Route::post('periods/{period}/reopen', [FinancialPeriodController::class, 'reopen'])->middleware('can:accounting.periods.manage')->name('periods.reopen');
                Route::get('financial-years/{year}/closing-preview', [FinancialPeriodController::class, 'closingPreview'])->middleware('can:accounting.periods.manage')->name('financial-years.closing-preview');
                Route::post('financial-years/{year}/close', [FinancialPeriodController::class, 'closeYear'])->middleware(['can:accounting.periods.manage', 'idempotent'])->name('financial-years.close');
                Route::post('financial-years/{year}/reopen', [FinancialPeriodController::class, 'reopenYear'])->middleware(['can:accounting.periods.manage', 'idempotent'])->name('financial-years.reopen');
                Route::post('opening-balances', [OpeningBalanceController::class, 'store'])->middleware(['can:accounting.journals.post', 'idempotent'])->name('opening-balances.store');

                Route::get('banks', [ChequeController::class, 'banks'])->middleware('can:accounting.cheques.view')->name('banks');
                Route::get('cheques', [ChequeController::class, 'index'])->middleware('can:accounting.cheques.view')->name('cheques.index');
                Route::get('cheques/deposit-accounts', [ChequeController::class, 'depositAccounts'])->middleware('can:accounting.cheques.view')->name('cheques.deposit-accounts');
                Route::post('cheques/deposit', [ChequeController::class, 'deposit'])->middleware(['can:accounting.cheques.manage', 'idempotent'])->name('cheques.deposit');
                Route::get('cheques/{cheque}', [ChequeController::class, 'show'])->middleware('can:accounting.cheques.view')->name('cheques.show');
                Route::post('cheques/{cheque}/clear', [ChequeController::class, 'clear'])->middleware(['can:accounting.cheques.manage', 'idempotent'])->name('cheques.clear');
                Route::post('cheques/{cheque}/return', [ChequeController::class, 'returnCheque'])->middleware(['can:accounting.cheques.manage', 'idempotent'])->name('cheques.return');
                Route::post('cheques/{cheque}/cancel', [ChequeController::class, 'cancel'])->middleware(['can:accounting.cheques.manage', 'idempotent'])->name('cheques.cancel');

                Route::get('deposits', [BankDepositController::class, 'index'])->middleware('can:accounting.deposits.view')->name('deposits.index');
                Route::get('deposits/options', [BankDepositController::class, 'options'])->middleware('can:accounting.deposits.view')->name('deposits.options');
                Route::post('deposits', [BankDepositController::class, 'store'])->middleware(['can:accounting.deposits.manage', 'idempotent'])->name('deposits.store');
                Route::get('deposits/{deposit}', [BankDepositController::class, 'show'])->middleware('can:accounting.deposits.view')->name('deposits.show');
                Route::post('deposits/{deposit}/slip', [BankDepositController::class, 'attachSlip'])->middleware('can:accounting.deposits.manage')->name('deposits.slip.store');
                Route::get('deposits/{deposit}/slip/{attachment}', [BankDepositController::class, 'slip'])->middleware('can:accounting.deposits.view')->name('deposits.slip.show');
                Route::post('deposits/{deposit}/reverse', [BankDepositController::class, 'reverse'])->middleware(['can:accounting.deposits.manage', 'idempotent'])->name('deposits.reverse');

                Route::get('reconciliations', [BankReconciliationController::class, 'index'])->middleware('can:accounting.reconciliation.view')->name('reconciliations.index');
                Route::get('reconciliations/options', [BankReconciliationController::class, 'options'])->middleware('can:accounting.reconciliation.view')->name('reconciliations.options');
                Route::post('reconciliations', [BankReconciliationController::class, 'store'])->middleware(['can:accounting.reconciliation.manage', 'idempotent'])->name('reconciliations.store');
                Route::get('reconciliations/{reconciliation}', [BankReconciliationController::class, 'show'])->middleware('can:accounting.reconciliation.view')->name('reconciliations.show');
                Route::patch('reconciliations/{reconciliation}', [BankReconciliationController::class, 'update'])->middleware('can:accounting.reconciliation.manage')->name('reconciliations.update');
                Route::put('reconciliations/{reconciliation}/lines', [BankReconciliationController::class, 'tick'])->middleware('can:accounting.reconciliation.manage')->name('reconciliations.tick');
                Route::post('reconciliations/{reconciliation}/complete', [BankReconciliationController::class, 'complete'])->middleware(['can:accounting.reconciliation.manage', 'idempotent'])->name('reconciliations.complete');
                Route::post('reconciliations/{reconciliation}/reopen', [BankReconciliationController::class, 'reopen'])->middleware(['can:accounting.reconciliation.manage', 'idempotent'])->name('reconciliations.reopen');
                Route::delete('reconciliations/{reconciliation}', [BankReconciliationController::class, 'destroy'])->middleware('can:accounting.reconciliation.manage')->name('reconciliations.destroy');
                Route::post('bank-transactions', [BankReconciliationController::class, 'storeTransaction'])->middleware(['can:accounting.reconciliation.manage', 'idempotent'])->name('bank-transactions.store');
                Route::post('reconciliations/{reconciliation}/statement', [BankReconciliationController::class, 'importStatement'])->middleware('can:accounting.reconciliation.manage')->name('reconciliations.statement');
                Route::post('reconciliations/{reconciliation}/auto-match', [BankReconciliationController::class, 'autoMatch'])->middleware('can:accounting.reconciliation.manage')->name('reconciliations.auto-match');
                Route::put('reconciliations/{reconciliation}/statement-lines/{statementLine}', [BankReconciliationController::class, 'matchLine'])->whereNumber('statementLine')->middleware('can:accounting.reconciliation.manage')->name('reconciliations.match');
                Route::get('bank-transactions', [BankReconciliationController::class, 'transactions'])->middleware('can:accounting.reconciliation.view')->name('bank-transactions.index');
                Route::post('bank-transactions/{bankTransaction}/reverse', [BankReconciliationController::class, 'reverseTransaction'])->middleware(['can:accounting.reconciliation.manage', 'idempotent'])->name('bank-transactions.reverse');

                Route::middleware('can:accounting.reports.view')->prefix('reports')->name('reports.')->group(function (): void {
                    Route::get('trial-balance', [FinancialReportController::class, 'trialBalance'])->name('trial-balance');
                    Route::get('general-ledger', [FinancialReportController::class, 'generalLedger'])->name('general-ledger');
                    Route::get('profit-and-loss', [FinancialReportController::class, 'profitAndLoss'])->name('profit-and-loss');
                    Route::get('balance-sheet', [FinancialReportController::class, 'balanceSheet'])->name('balance-sheet');
                    Route::get('cash-book', [FinancialReportController::class, 'cashBook'])->name('cash-book');
                    Route::get('daily-cash-summary', [FinancialReportController::class, 'dailyCashSummary'])->name('daily-cash-summary');
                });
            });

            // Master data (Phase 2.1). References in request bodies are public ULIDs.
            Route::prefix('master-data')->name('master-data.')->group(function (): void {
                Route::middleware('can:master_data.lookups.view')->group(function (): void {
                    Route::get('company', [CompanyController::class, 'show'])->name('company.show');
                    Route::get('branches', [BranchController::class, 'index'])->name('branches.index');
                    Route::get('branches/{branch}', [BranchController::class, 'show'])->name('branches.show');
                    Route::get('tax-categories', [LookupController::class, 'taxCategories'])->name('tax-categories.index');
                    Route::get('payment-terms', [LookupController::class, 'paymentTerms'])->name('payment-terms.index');
                    Route::get('price-lists', [LookupController::class, 'priceLists'])->name('price-lists.index');
                    Route::get('customer-categories', [LookupController::class, 'customerCategories'])->name('customer-categories.index');
                    Route::get('sales-routes', [LookupController::class, 'salesRoutes'])->name('sales-routes.index');
                });
                Route::middleware('can:settings.manage')->group(function (): void {
                    Route::post('company', [CompanyController::class, 'store'])->middleware('idempotent')->name('company.store');
                    Route::patch('company', [CompanyController::class, 'update'])->name('company.update');
                    Route::post('branches', [BranchController::class, 'store'])->middleware('idempotent')->name('branches.store');
                    Route::patch('branches/{branch}', [BranchController::class, 'update'])->name('branches.update');
                    Route::post('branches/{branch}/activate', [BranchController::class, 'activate'])->name('branches.activate');
                    Route::post('branches/{branch}/deactivate', [BranchController::class, 'deactivate'])->name('branches.deactivate');
                });

                Route::get('product-categories', [ProductCategoryController::class, 'index'])->middleware('can:master_data.products.view')->name('product-categories.index');
                Route::get('product-categories/{productCategory}', [ProductCategoryController::class, 'show'])->middleware('can:master_data.products.view')->name('product-categories.show');
                Route::middleware('can:master_data.categories.manage')->group(function (): void {
                    Route::post('product-categories', [ProductCategoryController::class, 'store'])->middleware('idempotent')->name('product-categories.store');
                    Route::patch('product-categories/{productCategory}', [ProductCategoryController::class, 'update'])->name('product-categories.update');
                    Route::post('product-categories/{productCategory}/activate', [ProductCategoryController::class, 'activate'])->name('product-categories.activate');
                    Route::post('product-categories/{productCategory}/deactivate', [ProductCategoryController::class, 'deactivate'])->name('product-categories.deactivate');
                    Route::delete('product-categories/{productCategory}', [ProductCategoryController::class, 'destroy'])->name('product-categories.destroy');
                });

                Route::get('units-of-measure', [UnitOfMeasureController::class, 'index'])->middleware('can:master_data.products.view')->name('units.index');
                Route::get('units-of-measure/{unitOfMeasure}', [UnitOfMeasureController::class, 'show'])->middleware('can:master_data.products.view')->name('units.show');
                Route::middleware('can:master_data.units.manage')->group(function (): void {
                    Route::post('units-of-measure', [UnitOfMeasureController::class, 'store'])->middleware('idempotent')->name('units.store');
                    Route::patch('units-of-measure/{unitOfMeasure}', [UnitOfMeasureController::class, 'update'])->name('units.update');
                    Route::post('units-of-measure/{unitOfMeasure}/activate', [UnitOfMeasureController::class, 'activate'])->name('units.activate');
                    Route::post('units-of-measure/{unitOfMeasure}/deactivate', [UnitOfMeasureController::class, 'deactivate'])->name('units.deactivate');
                    Route::delete('units-of-measure/{unitOfMeasure}', [UnitOfMeasureController::class, 'destroy'])->name('units.destroy');
                });

                Route::get('products', [ProductController::class, 'index'])->middleware('can:master_data.products.view')->name('products.index');
                Route::post('products', [ProductController::class, 'store'])->middleware(['can:master_data.products.create', 'idempotent'])->name('products.store');
                Route::post('products/import', [ProductController::class, 'import'])->middleware(['can:master_data.products.create', 'idempotent'])->name('products.import');
                Route::get('products/{product}', [ProductController::class, 'show'])->middleware('can:master_data.products.view')->name('products.show');
                Route::patch('products/{product}', [ProductController::class, 'update'])->middleware('can:master_data.products.update')->name('products.update');
                Route::post('products/{product}/activate', [ProductController::class, 'activate'])->middleware('can:master_data.products.deactivate')->name('products.activate');
                Route::post('products/{product}/deactivate', [ProductController::class, 'deactivate'])->middleware('can:master_data.products.deactivate')->name('products.deactivate');
                Route::delete('products/{product}', [ProductController::class, 'destroy'])->middleware('can:master_data.products.deactivate')->name('products.destroy');

                Route::get('customers', [CustomerController::class, 'index'])->middleware('can:master_data.customers.view')->name('customers.index');
                Route::post('customers', [CustomerController::class, 'store'])->middleware(['can:master_data.customers.create', 'idempotent'])->name('customers.store');
                Route::post('customers/import', [CustomerController::class, 'import'])->middleware(['can:master_data.customers.create', 'idempotent'])->name('customers.import');
                Route::get('customers/outstanding-summary', [CustomerController::class, 'outstandingSummary'])->middleware('can:master_data.customers.view')->name('customers.outstanding-summary');
                Route::get('customers/{customer}', [CustomerController::class, 'show'])->middleware('can:master_data.customers.view')->name('customers.show');
                Route::get('customers/{customer}/transactions', [CustomerController::class, 'transactions'])->middleware('can:master_data.customers.view')->name('customers.transactions');
                Route::get('customers/{customer}/statement', [CustomerController::class, 'statement'])->middleware('can:master_data.customers.view')->name('customers.statement');
                Route::patch('customers/{customer}', [CustomerController::class, 'update'])->middleware('can:master_data.customers.update')->name('customers.update');
                Route::put('customers/{customer}/credit', [CustomerController::class, 'updateCredit'])->middleware('can:master_data.customers.manage_credit')->name('customers.credit');
                Route::post('customers/{customer}/opening-balance', [CustomerController::class, 'storeOpeningBalance'])->middleware(['can:master_data.customers.manage_opening_balance', 'idempotent'])->name('customers.opening-balance');
                Route::post('customers/{customer}/activate', [CustomerController::class, 'activate'])->middleware('can:master_data.customers.update')->name('customers.activate');
                Route::post('customers/{customer}/deactivate', [CustomerController::class, 'deactivate'])->middleware('can:master_data.customers.update')->name('customers.deactivate');

                Route::get('suppliers', [SupplierController::class, 'index'])->middleware('can:master_data.suppliers.view')->name('suppliers.index');
                Route::post('suppliers', [SupplierController::class, 'store'])->middleware(['can:master_data.suppliers.create', 'idempotent'])->name('suppliers.store');
                Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->middleware('can:master_data.suppliers.view')->name('suppliers.show');
                Route::patch('suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('can:master_data.suppliers.update')->name('suppliers.update');
                Route::post('suppliers/{supplier}/activate', [SupplierController::class, 'activate'])->middleware('can:master_data.suppliers.update')->name('suppliers.activate');
                Route::post('suppliers/{supplier}/deactivate', [SupplierController::class, 'deactivate'])->middleware('can:master_data.suppliers.update')->name('suppliers.deactivate');

                Route::get('warehouses', [WarehouseController::class, 'index'])->middleware('can:master_data.warehouses.view')->name('warehouses.index');
                Route::get('warehouses/{warehouse}', [WarehouseController::class, 'show'])->middleware('can:master_data.warehouses.view')->name('warehouses.show');
                Route::middleware('can:master_data.warehouses.manage')->group(function (): void {
                    Route::post('warehouses', [WarehouseController::class, 'store'])->middleware('idempotent')->name('warehouses.store');
                    Route::patch('warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');
                    Route::post('warehouses/{warehouse}/activate', [WarehouseController::class, 'activate'])->name('warehouses.activate');
                    Route::post('warehouses/{warehouse}/deactivate', [WarehouseController::class, 'deactivate'])->name('warehouses.deactivate');
                });

                Route::get('sales-representatives', [SalesRepresentativeController::class, 'index'])->middleware('can:master_data.representatives.view')->name('representatives.index');
                Route::get('sales-representatives/{salesRepresentative}', [SalesRepresentativeController::class, 'show'])->middleware('can:master_data.representatives.view')->name('representatives.show');
                Route::get('sales-representatives/{salesRepresentative}/days-off', [RepresentativeDayOffController::class, 'index'])->middleware('can:master_data.representatives.view')->name('representatives.days-off.index');
                Route::middleware('can:master_data.representatives.manage')->group(function (): void {
                    Route::post('sales-representatives/{salesRepresentative}/days-off', [RepresentativeDayOffController::class, 'store'])->name('representatives.days-off.store');
                    Route::delete('sales-representatives/{salesRepresentative}/days-off/{date}', [RepresentativeDayOffController::class, 'destroy'])->where('date', '\d{4}-\d{2}-\d{2}')->name('representatives.days-off.destroy');
                    Route::post('sales-representatives', [SalesRepresentativeController::class, 'store'])->middleware('idempotent')->name('representatives.store');
                    Route::patch('sales-representatives/{salesRepresentative}', [SalesRepresentativeController::class, 'update'])->name('representatives.update');
                    Route::post('sales-representatives/{salesRepresentative}/activate', [SalesRepresentativeController::class, 'activate'])->name('representatives.activate');
                    Route::post('sales-representatives/{salesRepresentative}/deactivate', [SalesRepresentativeController::class, 'deactivate'])->name('representatives.deactivate');
                });
            });

            // Pricing (Phase 2.2). References in request bodies are public ULIDs.
            Route::prefix('pricing')->name('pricing.')->group(function (): void {
                Route::middleware('can:pricing.view')->group(function (): void {
                    Route::get('price-lists', [PriceListController::class, 'index'])->name('price-lists.index');
                    Route::get('price-lists/{priceList}', [PriceListController::class, 'show'])->name('price-lists.show');
                    Route::get('prices', [ProductPriceController::class, 'index'])->name('prices.index');
                    Route::get('prices/{productPrice}', [ProductPriceController::class, 'show'])->name('prices.show');
                    Route::get('products/{product}/price-history', [ProductPriceController::class, 'history'])->name('products.price-history');
                    Route::get('price-lookup', [PriceLookupController::class, 'lookup'])->name('price-lookup');
                    Route::get('discount-limits', [DiscountLimitController::class, 'index'])->name('discount-limits.index');
                    Route::get('discount-limits/{discountLimit}', [DiscountLimitController::class, 'show'])->name('discount-limits.show');
                    Route::post('discount-check', [DiscountLimitController::class, 'check'])->name('discount-check');
                });
                Route::middleware('can:pricing.manage')->group(function (): void {
                    Route::post('price-lists', [PriceListController::class, 'store'])->middleware('idempotent')->name('price-lists.store');
                    Route::patch('price-lists/{priceList}', [PriceListController::class, 'update'])->name('price-lists.update');
                    Route::post('price-lists/{priceList}/activate', [PriceListController::class, 'activate'])->name('price-lists.activate');
                    Route::post('price-lists/{priceList}/deactivate', [PriceListController::class, 'deactivate'])->name('price-lists.deactivate');
                    Route::post('price-lists/{priceList}/make-default', [PriceListController::class, 'makeDefault'])->name('price-lists.make-default');
                    Route::post('prices', [ProductPriceController::class, 'store'])->middleware('idempotent')->name('prices.store');
                    Route::patch('prices/{productPrice}', [ProductPriceController::class, 'update'])->name('prices.update');
                    Route::post('prices/{productPrice}/activate', [ProductPriceController::class, 'activate'])->name('prices.activate');
                    Route::post('prices/{productPrice}/deactivate', [ProductPriceController::class, 'deactivate'])->name('prices.deactivate');
                });
                Route::middleware('can:pricing.discounts.manage')->group(function (): void {
                    Route::post('discount-limits', [DiscountLimitController::class, 'store'])->middleware('idempotent')->name('discount-limits.store');
                    Route::patch('discount-limits/{discountLimit}', [DiscountLimitController::class, 'update'])->name('discount-limits.update');
                    Route::post('discount-limits/{discountLimit}/activate', [DiscountLimitController::class, 'activate'])->name('discount-limits.activate');
                    Route::post('discount-limits/{discountLimit}/deactivate', [DiscountLimitController::class, 'deactivate'])->name('discount-limits.deactivate');
                });
            });

            // Tax configuration (Phase 2.2). No rate is seeded; rates need a second user's approval.
            Route::prefix('tax')->name('tax.')->group(function (): void {
                Route::middleware('can:tax.view')->group(function (): void {
                    Route::get('types', [TaxTypeController::class, 'index'])->name('types.index');
                    Route::get('types/{taxType}', [TaxTypeController::class, 'show'])->name('types.show');
                    Route::get('categories', [TaxCategoryController::class, 'index'])->name('categories.index');
                    Route::get('categories/{taxCategory}', [TaxCategoryController::class, 'show'])->name('categories.show');
                    Route::get('rates', [TaxRateController::class, 'index'])->name('rates.index');
                    Route::get('rates/{taxRate}', [TaxRateController::class, 'show'])->name('rates.show');
                    Route::get('configuration', [TaxConfigurationController::class, 'configuration'])->name('configuration');
                    Route::post('calculate', [TaxConfigurationController::class, 'calculate'])->name('calculate');
                });
                Route::middleware('can:tax.manage')->group(function (): void {
                    Route::post('types', [TaxTypeController::class, 'store'])->middleware('idempotent')->name('types.store');
                    Route::patch('types/{taxType}', [TaxTypeController::class, 'update'])->name('types.update');
                    Route::post('types/{taxType}/activate', [TaxTypeController::class, 'activate'])->name('types.activate');
                    Route::post('types/{taxType}/deactivate', [TaxTypeController::class, 'deactivate'])->name('types.deactivate');
                    Route::post('categories', [TaxCategoryController::class, 'store'])->middleware('idempotent')->name('categories.store');
                    Route::patch('categories/{taxCategory}', [TaxCategoryController::class, 'update'])->name('categories.update');
                    Route::post('categories/{taxCategory}/activate', [TaxCategoryController::class, 'activate'])->name('categories.activate');
                    Route::post('categories/{taxCategory}/deactivate', [TaxCategoryController::class, 'deactivate'])->name('categories.deactivate');
                    Route::post('rates', [TaxRateController::class, 'store'])->middleware('idempotent')->name('rates.store');
                    Route::patch('rates/{taxRate}', [TaxRateController::class, 'update'])->name('rates.update');
                    Route::delete('rates/{taxRate}', [TaxRateController::class, 'destroy'])->name('rates.destroy');
                });
                Route::post('rates/{taxRate}/approve', [TaxRateController::class, 'approve'])->middleware(['can:tax.rates.approve', 'idempotent'])->name('rates.approve');
            });

            // Commercial rules (Phase 2.2): read-only checks and configuration.
            Route::prefix('commercial')->name('commercial.')->group(function (): void {
                Route::get('configuration', [CommercialController::class, 'configuration'])->middleware('can:pricing.view')->name('configuration');
                Route::get('customers/{customer}/credit-check', [CommercialController::class, 'creditCheck'])->middleware('can:master_data.customers.view')->name('customers.credit-check');
                Route::get('products/{product}/eligibility', [CommercialController::class, 'productEligibility'])->middleware('can:pricing.view')->name('products.eligibility');
            });

            // Inventory
            Route::prefix('inventory')->name('inventory.')->group(function (): void {
                Route::get('balances', [InventoryController::class, 'balances'])->middleware('can:inventory.view')->name('balances');
                Route::get('movements', [InventoryController::class, 'movements'])->middleware('can:inventory.view')->name('movements');
                Route::get('dashboard', [InventoryController::class, 'dashboard'])->middleware('can:inventory.view_all')->name('dashboard');
                Route::post('reconcile', [InventoryController::class, 'reconcile'])->middleware('can:inventory.reconcile')->name('reconcile');

                Route::post('adjustments', [StockAdjustmentController::class, 'store'])->middleware(['can:inventory.adjust', 'idempotent'])->name('adjustments.store');
                Route::get('adjustments/{stockAdjustment}', [StockAdjustmentController::class, 'show'])->middleware('can:inventory.view')->name('adjustments.show');
                Route::post('adjustments/{stockAdjustment}/post', [StockAdjustmentController::class, 'post'])->middleware(['can:inventory.adjust.post', 'idempotent'])->name('adjustments.post');

                Route::post('opening-stock/import', [OpeningStockController::class, 'import'])->middleware(['can:inventory.adjust', 'can:inventory.adjust.post', 'idempotent'])->name('opening-stock.import');

                Route::post('transfers', [StockTransferController::class, 'store'])->middleware(['can:inventory.transfer', 'idempotent'])->name('transfers.store');
                Route::get('transfers/{stockTransfer}', [StockTransferController::class, 'show'])->middleware('can:inventory.view')->name('transfers.show');
                Route::post('transfers/{stockTransfer}/post', [StockTransferController::class, 'post'])->middleware(['can:inventory.transfer', 'idempotent'])->name('transfers.post');

                Route::get('loading-sheets', [LoadingSheetController::class, 'index'])->middleware('can:inventory.view')->name('loading-sheets.index');
                Route::post('loading-sheets', [LoadingSheetController::class, 'store'])->middleware(['can:inventory.transfer', 'idempotent'])->name('loading-sheets.store');
                Route::get('loading-sheets/{stockTransfer}', [LoadingSheetController::class, 'show'])->middleware('can:inventory.view')->name('loading-sheets.show');
                Route::post('loading-sheets/{stockTransfer}/issue', [LoadingSheetController::class, 'issue'])->middleware(['can:inventory.transfer', 'idempotent'])->name('loading-sheets.issue');
                Route::post('loading-sheets/{stockTransfer}/confirm', [LoadingSheetController::class, 'confirm'])->middleware(['can:inventory.loading_sheets.confirm', 'idempotent'])->name('loading-sheets.confirm');
            });

            // Purchasing: goods received notes. References in request bodies are public ULIDs.
            Route::prefix('purchasing')->name('purchasing.')->group(function (): void {
                Route::get('grns', [GoodsReceivedNoteController::class, 'index'])->middleware('can:purchasing.view')->name('grns.index');
                Route::post('grns', [GoodsReceivedNoteController::class, 'store'])->middleware(['can:purchasing.create', 'idempotent'])->name('grns.store');
                Route::get('grns/{goodsReceivedNote}', [GoodsReceivedNoteController::class, 'show'])->middleware('can:purchasing.view')->name('grns.show');
                Route::put('grns/{goodsReceivedNote}', [GoodsReceivedNoteController::class, 'update'])->middleware('can:purchasing.create')->name('grns.update');
                Route::post('grns/{goodsReceivedNote}/post', [GoodsReceivedNoteController::class, 'post'])->middleware(['can:purchasing.post', 'idempotent'])->name('grns.post');
                Route::post('grns/{goodsReceivedNote}/cancel', [GoodsReceivedNoteController::class, 'cancel'])->middleware('can:purchasing.create')->name('grns.cancel');

                Route::get('suppliers/{supplier}/uninvoiced-lines', [PurchaseInvoiceController::class, 'uninvoiced'])->middleware('can:purchasing.view')->name('suppliers.uninvoiced-lines');
                Route::get('invoices', [PurchaseInvoiceController::class, 'index'])->middleware('can:purchasing.view')->name('invoices.index');
                Route::post('invoices', [PurchaseInvoiceController::class, 'store'])->middleware(['can:purchasing.create', 'idempotent'])->name('invoices.store');
                Route::get('invoices/{purchaseInvoice}', [PurchaseInvoiceController::class, 'show'])->middleware('can:purchasing.view')->name('invoices.show');
                Route::post('invoices/{purchaseInvoice}/post', [PurchaseInvoiceController::class, 'post'])->middleware(['can:purchasing.post', 'idempotent'])->name('invoices.post');
                Route::post('invoices/{purchaseInvoice}/cancel', [PurchaseInvoiceController::class, 'cancel'])->middleware('can:purchasing.create')->name('invoices.cancel');
                Route::post('invoices/{purchaseInvoice}/reverse', [PurchaseInvoiceController::class, 'reverse'])->middleware(['can:purchasing.post', 'idempotent'])->name('invoices.reverse');

                Route::get('payment-options', [SupplierPaymentController::class, 'options'])->middleware('can:purchasing.view')->name('payment-options');
                Route::get('payments', [SupplierPaymentController::class, 'index'])->middleware('can:purchasing.view')->name('payments.index');
                Route::post('payments', [SupplierPaymentController::class, 'store'])->middleware(['can:purchasing.payments.create', 'idempotent'])->name('payments.store');
                Route::get('payments/{supplierPayment}', [SupplierPaymentController::class, 'show'])->middleware('can:purchasing.view')->name('payments.show');
                Route::post('payments/{supplierPayment}/allocate', [SupplierPaymentController::class, 'allocate'])->middleware(['can:purchasing.payments.create', 'idempotent'])->name('payments.allocate');
                Route::post('payments/{supplierPayment}/reverse', [SupplierPaymentController::class, 'reverse'])->middleware(['can:purchasing.payments.create', 'idempotent'])->name('payments.reverse');

                Route::get('payables', [SupplierStatementController::class, 'payables'])->middleware('can:purchasing.view')->name('payables');
                Route::get('suppliers/{supplier}/statement', [SupplierStatementController::class, 'statement'])->middleware('can:purchasing.view')->name('suppliers.statement');
            });
            // Production: entries record finished goods made. References in request bodies are public ULIDs.
            Route::prefix('production')->name('production.')->group(function (): void {
                Route::get('entries', [ProductionEntryController::class, 'index'])->middleware('can:production.view')->name('entries.index');
                Route::post('entries', [ProductionEntryController::class, 'store'])->middleware(['can:production.create', 'idempotent'])->name('entries.store');
                Route::get('entries/{productionEntry}', [ProductionEntryController::class, 'show'])->middleware('can:production.view')->name('entries.show');
                Route::put('entries/{productionEntry}', [ProductionEntryController::class, 'update'])->middleware('can:production.create')->name('entries.update');
                Route::post('entries/{productionEntry}/post', [ProductionEntryController::class, 'post'])->middleware(['can:production.post', 'idempotent'])->name('entries.post');
                Route::post('entries/{productionEntry}/cancel', [ProductionEntryController::class, 'cancel'])->middleware('can:production.create')->name('entries.cancel');
            });

            // Sales & collections
            Route::get('sales/invoices', [SalesInvoiceController::class, 'index'])->middleware('can:sales.invoices.view')->name('sales.invoices.index');
            Route::post('sales/invoices/price-preview', [SalesInvoiceController::class, 'previewPrices'])->middleware('can:sales.invoices.create')->name('sales.invoices.price-preview');
            Route::post('sales/invoices', [SalesInvoiceController::class, 'store'])->middleware(['can:sales.invoices.create', 'idempotent'])->name('sales.invoices.store');
            Route::get('sales/invoices/{salesInvoice}', [SalesInvoiceController::class, 'show'])->middleware('can:sales.invoices.view')->name('sales.invoices.show');
            Route::put('sales/invoices/{salesInvoice}', [SalesInvoiceController::class, 'update'])->middleware(['can:sales.invoices.edit', 'idempotent'])->name('sales.invoices.update');
            Route::post('sales/invoices/{salesInvoice}/post', [SalesInvoiceController::class, 'post'])->middleware(['can:sales.invoices.post', 'idempotent'])->name('sales.invoices.post');
            Route::post('sales/invoices/{salesInvoice}/cancel', [SalesInvoiceController::class, 'cancel'])->middleware('can:sales.invoices.cancel')->name('sales.invoices.cancel');
            Route::post('sales/invoices/{salesInvoice}/reverse', [SalesInvoiceController::class, 'reverse'])->middleware(['can:sales.invoices.cancel', 'idempotent'])->name('sales.invoices.reverse');

            Route::get('sales/returns', [SalesReturnController::class, 'index'])->middleware('can:sales.returns.create')->name('sales.returns.index');
            Route::post('sales/returns', [SalesReturnController::class, 'store'])->middleware(['can:sales.returns.create', 'idempotent'])->name('sales.returns.store');
            Route::get('sales/returns/{salesReturn}', [SalesReturnController::class, 'show'])->middleware('can:sales.returns.create')->name('sales.returns.show');

            Route::get('collections/receipts', [CustomerReceiptController::class, 'index'])->middleware('can:collections.receipts.view')->name('collections.receipts.index');
            Route::get('collections/payment-methods', [CustomerReceiptController::class, 'paymentMethods'])->middleware('can:collections.receipts.view')->name('collections.payment-methods.index');
            Route::get('collections/cash-bank-accounts', [CustomerReceiptController::class, 'cashBankAccounts'])->middleware('can:collections.receipts.view')->name('collections.cash-bank-accounts.index');
            Route::post('collections/receipts', [CustomerReceiptController::class, 'store'])->middleware(['can:collections.receipts.post', 'idempotent'])->name('collections.receipts.store');
            Route::get('collections/receipts/{customerReceipt}', [CustomerReceiptController::class, 'show'])->middleware('can:collections.receipts.view')->name('collections.receipts.show');
            Route::post('collections/receipts/{customerReceipt}/reverse', [CustomerReceiptController::class, 'reverse'])->middleware(['can:collections.receipts.reverse', 'idempotent'])->name('collections.receipts.reverse');

            // Expenses
            Route::get('expenses', [ExpenseController::class, 'index'])->middleware('can:expenses.view')->name('expenses.index');
            Route::get('expenses/options', [ExpenseController::class, 'options'])->middleware('can:expenses.view')->name('expenses.options');
            Route::post('expenses', [ExpenseController::class, 'store'])->middleware(['can:expenses.create', 'idempotent'])->name('expenses.store');
            Route::get('expenses/{expense}', [ExpenseController::class, 'show'])->middleware('can:expenses.view')->name('expenses.show');
            Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve'])->middleware('can:expenses.approve')->name('expenses.approve');
            Route::post('expenses/{expense}/reject', [ExpenseController::class, 'reject'])->middleware('can:expenses.approve')->name('expenses.reject');
            Route::post('expenses/{expense}/post', [ExpenseController::class, 'post'])->middleware(['can:expenses.post', 'idempotent'])->name('expenses.post');
            Route::post('expenses/{expense}/reverse', [ExpenseController::class, 'reverse'])->middleware(['can:expenses.post', 'idempotent'])->name('expenses.reverse');

            // Mobile & GPS
            Route::get('mobile/devices', [MobileSyncController::class, 'index'])->middleware('can:mobile.devices.manage')->name('mobile.devices.index');
            Route::post('mobile/devices', [MobileSyncController::class, 'register'])->middleware('can:mobile.sync')->name('mobile.devices.register');
            Route::post('mobile/devices/{device}/approve', [MobileSyncController::class, 'approve'])->middleware('can:mobile.devices.manage')->name('mobile.devices.approve');
            Route::post('mobile/devices/{device}/block', [MobileSyncController::class, 'block'])->middleware('can:mobile.devices.manage')->name('mobile.devices.block');
            Route::post('mobile/sync', [MobileSyncController::class, 'sync'])->middleware(['can:mobile.sync', 'throttle:sync'])->name('mobile.sync');
            Route::post('mobile/invoice-number-blocks', [MobileSyncController::class, 'numberBlock'])->middleware('can:mobile.sync')->name('mobile.invoice-number-blocks');
            Route::get('mobile/tracking-schedule', [MobileSyncController::class, 'trackingSchedule'])->middleware('can:mobile.sync')->name('mobile.tracking-schedule');
            Route::get('mobile/snapshot', [MobileSyncController::class, 'snapshot'])->middleware('can:mobile.sync')->name('mobile.snapshot');
            Route::get('mobile/sync/{batch}', [MobileSyncController::class, 'batch'])->middleware('can:mobile.sync')->name('mobile.sync.show');
            Route::get('gps/route-history', [GpsController::class, 'routeHistory'])->middleware('can:gps.view')->name('gps.route-history');
            Route::get('gps/latest', [GpsController::class, 'latest'])->middleware('can:gps.view')->name('gps.latest');
            Route::get('gps/my-route', [GpsController::class, 'myRoute'])->middleware('can:mobile.sync')->name('gps.my-route');
            Route::get('gps/history', [GpsController::class, 'history'])->middleware('can:gps.view')->name('gps.history');

            // Distribution: route management (no customer coordinates). References are public ULIDs.
            Route::prefix('distribution')->name('distribution.')->group(function (): void {
                Route::middleware('can:distribution.routes.view')->group(function (): void {
                    Route::get('routes', [SalesRouteController::class, 'index'])->name('routes.index');
                    Route::get('routes/{salesRoute}', [SalesRouteController::class, 'show'])->name('routes.show');
                    Route::get('routes/{salesRoute}/schedules', [SalesRouteController::class, 'schedules'])->name('routes.schedules');
                    Route::get('routes/{salesRoute}/customers', [SalesRouteController::class, 'customers'])->name('routes.customers');
                    Route::get('routes/{salesRoute}/customer-history', [SalesRouteController::class, 'customerHistory'])->name('routes.customer-history');
                    Route::get('route-schedules', [SalesRouteController::class, 'scheduleBoard'])->name('route-schedules.index');
                    Route::get('route-customers', [SalesRouteController::class, 'customerSearch'])->name('route-customers.index');
                    Route::get('route-customers/cities', [SalesRouteController::class, 'customerCities'])->name('route-customers.cities');
                    Route::get('customers/{customer}/route-history', [SalesRouteController::class, 'customerRouteHistory'])->name('customers.route-history');
                });
                Route::middleware('can:distribution.routes.manage')->group(function (): void {
                    Route::post('routes', [SalesRouteController::class, 'store'])->middleware('idempotent')->name('routes.store');
                    Route::patch('routes/{salesRoute}', [SalesRouteController::class, 'update'])->name('routes.update');
                    Route::post('routes/{salesRoute}/activate', [SalesRouteController::class, 'activate'])->name('routes.activate');
                    Route::post('routes/{salesRoute}/deactivate', [SalesRouteController::class, 'deactivate'])->name('routes.deactivate');
                    Route::post('routes/{salesRoute}/schedules', [SalesRouteController::class, 'addSchedule'])->middleware('idempotent')->name('routes.schedules.store');
                    Route::post('route-schedules/{routeSchedule}/end', [SalesRouteController::class, 'endSchedule'])->name('route-schedules.end');
                    Route::post('routes/{salesRoute}/customers', [SalesRouteController::class, 'assignCustomers'])->name('routes.customers.assign');
                    Route::put('routes/{salesRoute}/customers/sequence', [SalesRouteController::class, 'reorderCustomers'])->name('routes.customers.sequence');
                    Route::delete('routes/{salesRoute}/customers/{customer}', [SalesRouteController::class, 'removeCustomer'])->name('routes.customers.remove');
                });
            });

            // Reports
            Route::get('reports/sales-summary', [ReportController::class, 'salesSummary'])->middleware('can:reports.sales.view')->name('reports.sales-summary');
            Route::get('reports/daily-summary', [ReportController::class, 'dailySummary'])->middleware('can:reports.sales.view')->name('reports.daily-summary');
            Route::get('reports/daily-detail', [ReportController::class, 'dailyDetail'])->middleware('can:reports.sales.view')->name('reports.daily-detail');
            Route::get('reports/period-summary', [ReportController::class, 'periodSummary'])->middleware('can:reports.sales.view')->name('reports.period-summary');
            Route::get('reports/item-sales', [ReportController::class, 'itemSales'])->middleware('can:reports.sales.view')->name('reports.item-sales');
            Route::get('reports/receivables-aging', [ReportController::class, 'receivablesAging'])->middleware('can:reports.receivables.view')->name('reports.receivables-aging');

            // Reports & Analytics: each report authorises itself (see ReportCatalogue).
            Route::get('reports/catalog', [AnalyticsController::class, 'catalog'])->name('reports.catalog');
            Route::get('reports/filter-options', [AnalyticsController::class, 'filterOptions'])->name('reports.filter-options');
            Route::get('reports/dashboard', [AnalyticsController::class, 'dashboard'])->name('reports.dashboard');
            Route::get('reports/run/{key}', [AnalyticsController::class, 'run'])->name('reports.run');
            Route::get('reports/export/{key}', [AnalyticsController::class, 'export'])->name('reports.export');
        });
    });
});

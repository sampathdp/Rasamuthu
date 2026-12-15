<?php

namespace App\Providers;

use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Collections\Console\ImportCustomerOpeningBalancesCommand;
use App\Modules\Core\Console\CreateCompanyCommand;
use App\Modules\Core\Console\GenerateSchemaDocsCommand;
use App\Modules\Identity\Console\CreateAdministratorCommand;
use App\Modules\Inventory\Console\ReconcileInventoryCommand;
use App\Modules\MobileSync\Handlers\CustomerReceiptSyncHandler;
use App\Modules\MobileSync\Handlers\ExpenseSyncHandler;
use App\Modules\MobileSync\Handlers\GpsPointsSyncHandler;
use App\Modules\MobileSync\Handlers\SalesInvoiceSyncHandler;
use App\Modules\MobileSync\Handlers\SalesReturnSyncHandler;
use App\Modules\MobileSync\Services\SyncHandlerRegistry;
use App\Modules\Tax\Services\TaxCalculator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Registers cross-module wiring: mobile sync handlers and console commands.
 * Per-request stateful resolvers are scoped so queue workers never leak state between jobs.
 */
class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([
            SalesInvoiceSyncHandler::class,
            SalesReturnSyncHandler::class,
            CustomerReceiptSyncHandler::class,
            ExpenseSyncHandler::class,
            GpsPointsSyncHandler::class,
        ], 'mobile-sync-handlers');

        $this->app->singleton(SyncHandlerRegistry::class, fn (Application $app) => new SyncHandlerRegistry($app->tagged('mobile-sync-handlers')));

        $this->app->scoped(AccountResolver::class);
        $this->app->scoped(TaxCalculator::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CreateAdministratorCommand::class,
                CreateCompanyCommand::class,
                ReconcileInventoryCommand::class,
                GenerateSchemaDocsCommand::class,
                ImportCustomerOpeningBalancesCommand::class,
            ]);
        }
    }
}

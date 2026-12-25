<?php

namespace App\Providers;

use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Collections\Console\AllocateMobileReceiptsCommand;
use App\Modules\Collections\Console\ImportCustomerOpeningBalancesCommand;
use App\Modules\Core\Console\CreateCompanyCommand;
use App\Modules\Core\Console\GenerateSchemaDocsCommand;
use App\Modules\GPS\Console\MatchGpsRoutesCommand;
use App\Modules\GPS\MapMatching\MapMatcher;
use App\Modules\GPS\MapMatching\NullMapMatcher;
use App\Modules\GPS\MapMatching\OsrmMapMatcher;
use App\Modules\Identity\Console\CreateAdministratorCommand;
use App\Modules\Inventory\Console\ReconcileInventoryCommand;
use App\Modules\MobileSync\Handlers\CustomerLocationSyncHandler;
use App\Modules\MobileSync\Handlers\CustomerReceiptSyncHandler;
use App\Modules\MobileSync\Handlers\CustomerSyncHandler;
use App\Modules\MobileSync\Handlers\ExpenseSyncHandler;
use App\Modules\MobileSync\Handlers\GpsPointsSyncHandler;
use App\Modules\MobileSync\Handlers\SalesInvoiceSyncHandler;
use App\Modules\MobileSync\Handlers\SalesReturnSyncHandler;
use App\Modules\MobileSync\Services\SyncHandlerRegistry;
use App\Modules\Sales\Console\MoveUnsellableReturnsCommand;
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
            CustomerSyncHandler::class,
            CustomerLocationSyncHandler::class,
            SalesInvoiceSyncHandler::class,
            SalesReturnSyncHandler::class,
            CustomerReceiptSyncHandler::class,
            ExpenseSyncHandler::class,
            GpsPointsSyncHandler::class,
        ], 'mobile-sync-handlers');

        $this->app->singleton(SyncHandlerRegistry::class, fn (Application $app) => new SyncHandlerRegistry($app->tagged('mobile-sync-handlers')));

        $this->app->singleton(MapMatcher::class, function (): MapMatcher {
            $cfg = (array) config('erp.gps.matching');
            if (($cfg['provider'] ?? 'none') === 'osrm' && ! empty($cfg['base_url'])) {
                return new OsrmMapMatcher((string) $cfg['base_url'], (string) $cfg['profile'], (int) $cfg['timeout_seconds']);
            }

            return new NullMapMatcher;
        });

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
                AllocateMobileReceiptsCommand::class,
                ImportCustomerOpeningBalancesCommand::class,
                MatchGpsRoutesCommand::class,
                MoveUnsellableReturnsCommand::class,
            ]);
        }
    }
}

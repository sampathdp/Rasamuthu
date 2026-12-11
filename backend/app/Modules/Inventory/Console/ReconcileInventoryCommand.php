<?php

namespace App\Modules\Inventory\Console;

use App\Modules\Inventory\Services\InventoryReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileInventoryCommand extends Command
{
    protected $signature = 'erp:inventory-reconcile';

    protected $description = 'Verify stock balances and valuations against the stock movement ledger';

    public function handle(InventoryReconciliationService $service): int
    {
        $result = $service->reconcile();

        $this->table(['Check', 'Result'], [
            ['Bucket quantity mismatches', count($result['bucket_mismatches'])],
            ['Valuation mismatches', count($result['valuation_mismatches'])],
            ['Inventory value (projection)', $result['inventory_value']],
            ['Inventory GL balance', $result['gl_inventory_balance'] ?? 'n/a'],
            ['Value vs GL difference', $result['gl_difference'] ?? 'n/a'],
        ]);

        if (! $result['balanced']) {
            Log::critical('inventory.reconciliation_failed', $result);
            $this->error('Inventory projections do not match the stock movement ledger. Investigate before posting further stock.');

            return self::FAILURE;
        }

        if ($result['gl_difference'] !== null && $result['gl_difference'] !== '0.00') {
            Log::warning('inventory.gl_difference', $result);
            $this->warn('Inventory value differs from the GL control account (see docs/inventory/INVENTORY_DESIGN.md).');
        }

        $this->info('Inventory ledger reconciled.');

        return self::SUCCESS;
    }
}

<?php

/*
 * Worker process for tests/Feature/Concurrency. Each invocation is a separate PHP process with
 * its own database connection, so row locks and unique constraints are exercised for real.
 *
 * Usage: php concurrency-worker.php <scenario> <json-arguments>
 * Prints one JSON line with the outcome. Refuses to run against non-test databases.
 */

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Services\SyncBatchProcessor;
use App\Modules\Pricing\Services\ProductPriceService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Vehicles\Services\VehicleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');
if (! str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refusing to run against database [{$database}].\n");
    exit(2);
}

[$script, $scenario, $json] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

// Start all workers at the same moment to maximise contention.
if (isset($args['start_at'])) {
    time_sleep_until((float) $args['start_at']);
}

$outcome = ['ok' => 0, 'rejected' => [], 'values' => []];

$attempt = function (callable $callback) use (&$outcome): void {
    try {
        $value = $callback();
        $outcome['ok']++;
        if ($value !== null) {
            $outcome['values'][] = $value;
        }
    } catch (BusinessRuleException $exception) {
        $outcome['rejected'][] = $exception->errorCode;
    }
};

switch ($scenario) {
    case 'document-numbers':
        $numbers = app(DocumentNumberService::class);
        for ($i = 0; $i < $args['count']; $i++) {
            $attempt(fn () => DB::transaction(fn () => $numbers->next('sales_invoice', '2026-12-05')));
        }
        break;

    case 'stock-issue':
        $ledger = app(InventoryLedgerService::class);
        for ($i = 0; $i < $args['count']; $i++) {
            $attempt(fn () => $ledger->post('concurrency_test', $args['worker'] * 100000 + $i, null, '2026-12-05', [
                new StockMovementData(
                    productId: $args['product_id'],
                    warehouseId: $args['warehouse_id'],
                    locationId: $args['location_id'],
                    quantity: '-'.$args['quantity'],
                    movementType: MovementType::SalesIssue,
                    enteredUnitId: $args['unit_id'],
                    enteredQuantity: '-'.$args['quantity'],
                ),
            ]) && null);
        }
        break;

    case 'post-invoice':
        $attempt(fn () => app(SalesInvoiceService::class)->post(SalesInvoice::query()->findOrFail($args['invoice_id']))->invoice_number);
        break;

    case 'sync':
        $result = app(SyncBatchProcessor::class)->process(
            User::query()->findOrFail($args['user_id']),
            MobileDevice::query()->findOrFail($args['device_id']),
            $args['batch_id'],
            $args['items'],
        );
        $outcome['values'] = array_column($result['results'], 'status');
        break;

    case 'create-customer':
        // Validation has already passed in every worker; only the unique index can stop the race.
        try {
            $attempt(fn () => app(CustomerService::class)->create([
                'code' => $args['code'],
                'name' => 'Concurrent customer '.$args['worker'],
                'branch_id' => $args['branch_id'],
            ])->ulid);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062) {
                throw $exception;
            }
            $outcome['rejected'][] = 'DUPLICATE_RECORD';
        }
        break;

    case 'assign-vehicle':
        $attempt(fn () => app(VehicleService::class)->assign(
            Vehicle::query()->findOrFail($args['vehicle_id']),
            ['sales_representative_id' => $args['sales_representative_id'], 'assigned_from' => now()->addSeconds($args['worker'] + 1)->toDateTimeString()],
        )->id);
        break;

    case 'create-price':
        // Every worker passes validation; only the product row lock can stop overlapping periods.
        $attempt(fn () => app(ProductPriceService::class)->create([
            'price_list_id' => $args['price_list_id'],
            'product_id' => $args['product_id'],
            'unit_id' => $args['unit_id'],
            'price' => (string) (100 + $args['worker']),
            'effective_from' => $args['effective_from'],
            'supersede' => $args['supersede'],
        ])->ulid);
        break;

    default:
        fwrite(STDERR, "Unknown scenario {$scenario}\n");
        exit(2);
}

echo json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL;

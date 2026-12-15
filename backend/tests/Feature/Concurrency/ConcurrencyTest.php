<?php

namespace Tests\Feature\Concurrency;

use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Vehicles\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsSalesFixtures;
use Tests\Concerns\RunsConcurrentWorkers;
use Tests\TestCase;

/**
 * Runs real parallel PHP processes against the isolated MySQL test database.
 */
#[Group('concurrency')]
class ConcurrencyTest extends TestCase
{
    use BuildsErpFixtures, BuildsSalesFixtures, RunsConcurrentWorkers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCommittedDatabase();
        $this->setUpErp();
    }

    public function test_parallel_invoice_numbering_produces_unique_gapless_numbers(): void
    {
        $outcomes = $this->runWorkers('document-numbers', 8, fn (): array => ['count' => 25]);

        $numbers = collect($outcomes)->flatMap(fn (array $o) => $o['values']);
        $this->assertCount(200, $numbers);
        $this->assertCount(200, $numbers->unique());

        $sequence = $numbers->map(fn (string $n): int => (int) substr($n, -6))->sort()->values()->all();
        $this->assertSame(range(1, 200), $sequence);
        $this->assertSame(201, (int) DB::table('document_sequences')->where('document_type', 'sales_invoice')->value('next_number'));
    }

    public function test_parallel_stock_issues_never_oversell_and_the_ledger_reconciles(): void
    {
        $product = $this->product();
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '100', '25.00');

        $outcomes = $this->runWorkers('stock-issue', 8, fn (): array => [
            'count' => 20,
            'quantity' => '1',
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'location_id' => $warehouse->defaultLocationId(),
            'unit_id' => (int) $product->base_unit_id,
        ]);

        $succeeded = array_sum(array_column($outcomes, 'ok'));
        $rejections = collect($outcomes)->flatMap(fn (array $o) => $o['rejected']);

        $this->assertSame(100, $succeeded);
        $this->assertCount(60, $rejections);
        $this->assertSame(['INSUFFICIENT_STOCK'], $rejections->unique()->values()->all());
        $this->assertSame('0.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));

        $reconciliation = app(InventoryReconciliationService::class)->reconcile();
        $this->assertTrue($reconciliation['ledger_matches_projections'], json_encode($reconciliation));
        $this->assertSame('0.00', $reconciliation['inventory_value']);
    }

    public function test_the_same_invoice_posted_in_parallel_is_posted_exactly_once(): void
    {
        $product = $this->product('200.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '10', '120');
        $invoice = $this->draftInvoice($this->customer(), $warehouse, [['product' => $product, 'quantity' => '4']], 'cash');

        $outcomes = $this->runWorkers('post-invoice', 6, fn (): array => ['invoice_id' => $invoice->id]);

        $this->assertSame(1, array_sum(array_column($outcomes, 'ok')));
        $this->assertSame(['DOCUMENT_NOT_DRAFT'], collect($outcomes)->flatMap(fn (array $o) => $o['rejected'])->unique()->values()->all());
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'sales_invoice')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('source_type', 'sales_invoice')->count());
        $this->assertSame('6.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
    }

    public function test_the_same_mobile_transaction_synced_in_parallel_creates_one_invoice(): void
    {
        $product = $this->product('50.0000');
        $warehouse = $this->warehouse();
        $this->receiveStock($product, $warehouse, '30', '20');
        $user = $this->userWithPermissions(['mobile.sync', 'sales.invoices.create']);
        $representativeId = DB::table('sales_representatives')->insertGetId([
            'ulid' => (string) Str::ulid(), 'branch_id' => $this->branch->id, 'user_id' => $user->id,
            'code' => 'REP-PAR', 'name' => 'Parallel rep', 'cash_holding_limit' => '0', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // A representative bills only from the vehicle assigned to them.
        $vehicle = Vehicle::factory()->create(['branch_id' => $this->branch->id]);
        $warehouse->forceFill(['vehicle_id' => $vehicle->id, 'warehouse_type' => 'vehicle'])->save();
        DB::table('vehicle_assignments')->insert(['vehicle_id' => $vehicle->id, 'sales_representative_id' => $representativeId, 'assigned_from' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
        $deviceId = DB::table('mobile_devices')->insertGetId([
            'ulid' => (string) Str::ulid(), 'device_identifier' => 'parallel-device', 'platform' => 'android',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('device_assignments')->insert([
            'mobile_device_id' => $deviceId, 'sales_representative_id' => $representativeId,
            'assigned_from' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $item = [
            'client_transaction_id' => (string) Str::ulid(),
            'type' => 'sales_invoice',
            'payload' => [
                'customer_id' => $this->customer(['default_sales_representative_id' => $representativeId])->ulid,
                'warehouse_id' => $warehouse->ulid,
                'sale_type' => 'cash',
                'invoice_date' => '2026-12-05',
                'items' => [['product_id' => $product->ulid, 'unit_code' => 'PKT', 'quantity' => '3']],
            ],
        ];

        $outcomes = $this->runWorkers('sync', 5, fn (int $worker): array => [
            'user_id' => $user->id, 'device_id' => $deviceId, 'batch_id' => (string) Str::ulid(), 'items' => [$item],
        ]);

        $statuses = collect($outcomes)->flatMap(fn (array $o) => $o['values']);
        $this->assertSame(1, $statuses->filter(fn ($s) => $s === 'processed')->count(), $statuses->toJson());
        $this->assertSame(1, DB::table('sales_invoices')->count());
        $this->assertSame('27.0000', app(InventoryLedgerService::class)->availableQuantity($product->id, $warehouse->id));
    }
}

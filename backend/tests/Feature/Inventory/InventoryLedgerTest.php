<?php

namespace Tests\Feature\Inventory;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Exceptions\InsufficientStockException;
use App\Modules\Inventory\Models\InventoryValuation;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Inventory\Services\InventoryReconciliationService;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class InventoryLedgerTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private InventoryLedgerService $ledger;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
        $this->ledger = app(InventoryLedgerService::class);
        $this->product = $this->product();
        $this->warehouse = $this->warehouse();
    }

    private function movement(string $quantity, MovementType $type, ?string $unitCost = null, ?Warehouse $warehouse = null): StockMovementData
    {
        $warehouse ??= $this->warehouse;

        return new StockMovementData(
            productId: $this->product->id,
            warehouseId: $warehouse->id,
            locationId: $warehouse->defaultLocationId(),
            quantity: $quantity,
            movementType: $type,
            enteredUnitId: (int) $this->product->base_unit_id,
            enteredQuantity: $quantity,
            unitCost: $unitCost,
        );
    }

    private function valuation(): InventoryValuation
    {
        return InventoryValuation::query()->where('product_id', $this->product->id)->where('warehouse_id', $this->warehouse->id)->firstOrFail();
    }

    public function test_issues_take_the_oldest_stock_first(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('100', MovementType::PurchaseReceipt, '50.00')]);
        $this->ledger->post('test', 2, 'R2', '2026-12-02', [$this->movement('50', MovementType::PurchaseReceipt, '62.00')]);

        $valuation = $this->valuation();
        $this->assertSame('150.0000', (string) $valuation->quantity);
        $this->assertSame('8100.0000', (string) $valuation->total_value);
        $this->assertSame('54.000000', (string) $valuation->average_unit_cost);

        [$issue] = $this->ledger->post('test', 3, 'S1', '2026-12-03', [$this->movement('-30', MovementType::SalesIssue)]);
        $this->assertSame('50.000000', (string) $issue->unit_cost);
        $this->assertSame('-1500.0000', (string) $issue->total_cost);

        // The next issue finishes the first layer (70 at 50) and starts the second (10 at 62).
        [$second] = $this->ledger->post('test', 4, 'S2', '2026-12-04', [$this->movement('-80', MovementType::SalesIssue)]);
        $this->assertSame('-4120.0000', (string) $second->total_cost);
        $this->assertSame('40.0000', $this->ledger->availableQuantity($this->product->id, $this->warehouse->id));
        $this->assertSame('2480.0000', (string) $this->valuation()->total_value);
        $this->assertSame([], app(InventoryReconciliationService::class)->reconcile()['layer_mismatches']);
    }

    public function test_issuing_the_last_unit_clears_residual_value(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('3', MovementType::PurchaseReceipt, '10.00')]);
        $this->ledger->post('test', 2, 'R2', '2026-12-01', [$this->movement('3', MovementType::PurchaseReceipt, '10.01')]);
        $this->ledger->post('test', 3, 'S1', '2026-12-02', [$this->movement('-1', MovementType::SalesIssue)]);
        $this->ledger->post('test', 4, 'S2', '2026-12-02', [$this->movement('-5', MovementType::SalesIssue)]);

        $valuation = $this->valuation();
        $this->assertSame('0.0000', (string) $valuation->quantity);
        $this->assertSame('0.0000', (string) $valuation->total_value);
        $this->assertSame('0.0000', (string) DB::table('stock_movements')->where('product_id', $this->product->id)->sum('total_cost'));
    }

    public function test_negative_stock_is_blocked_and_nothing_is_written(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);

        try {
            $this->ledger->post('test', 2, 'S1', '2026-12-02', [$this->movement('-6', MovementType::SalesIssue)]);
            $this->fail('Negative stock was allowed.');
        } catch (InsufficientStockException $exception) {
            $this->assertSame('INSUFFICIENT_STOCK', $exception->errorCode);
        }

        $this->assertSame(1, DB::table('stock_movements')->count());
        $this->assertSame('5.0000', $this->ledger->availableQuantity($this->product->id, $this->warehouse->id));
    }

    public function test_negative_stock_is_blocked_even_when_the_warehouse_allows_it(): void
    {
        $this->warehouse->forceFill(['allow_negative_stock' => true])->save();

        $this->expectException(InsufficientStockException::class);
        $this->ledger->post('test', 1, 'S1', '2026-12-02', [$this->movement('-2', MovementType::SalesIssue)]);
    }

    public function test_a_sale_may_go_below_zero_up_to_the_products_limit(): void
    {
        $this->product->forceFill(['negative_stock_limit' => '100'])->save();
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);

        [$sale] = $this->ledger->post('test', 2, 'S1', '2026-12-02', [$this->movement('-105', MovementType::SalesIssue)]);
        $this->assertSame('-1050.0000', (string) $sale->total_cost);
        $this->assertSame('-100.0000', $this->ledger->availableQuantity($this->product->id, $this->warehouse->id));

        $this->expectException(InsufficientStockException::class);
        $this->ledger->post('test', 3, 'S2', '2026-12-02', [$this->movement('-1', MovementType::SalesIssue)]);
    }

    public function test_arriving_stock_fills_the_shortfall_first(): void
    {
        $this->product->forceFill(['negative_stock_limit' => '100', 'standard_cost' => '10'])->save();
        $this->ledger->post('test', 1, 'S1', '2026-12-01', [$this->movement('-8', MovementType::SalesIssue)]);

        // Covers part, then the rest with 2 left over that carry the cost difference.
        $this->ledger->post('test', 2, 'R1', '2026-12-02', [$this->movement('3', MovementType::PurchaseReceipt, '12.00')]);
        $this->ledger->post('test', 3, 'R2', '2026-12-03', [$this->movement('7', MovementType::PurchaseReceipt, '12.00')]);

        $this->assertSame('2.0000', (string) $this->valuation()->quantity);
        $this->assertSame('40.0000', (string) $this->valuation()->total_value);
        $this->assertSame([], app(InventoryReconciliationService::class)->reconcile()['layer_mismatches']);

        [$sale] = $this->ledger->post('test', 4, 'S2', '2026-12-04', [$this->movement('-2', MovementType::SalesIssue)]);
        $this->assertSame('-40.0000', (string) $sale->total_cost);
    }

    public function test_reversing_a_short_sale_clears_the_shortfall(): void
    {
        $this->product->forceFill(['negative_stock_limit' => '100', 'standard_cost' => '10'])->save();
        $this->ledger->post('test', 1, 'S1', '2026-12-01', [$this->movement('-8', MovementType::SalesIssue)]);

        $this->ledger->reverseSource('test', 1, '2026-12-02');

        $this->assertSame('0.0000', (string) $this->valuation()->quantity);
        $this->assertSame('0.0000', (string) $this->valuation()->total_value);
        $this->assertSame([], app(InventoryReconciliationService::class)->reconcile()['layer_mismatches']);
    }

    public function test_a_transfer_keeps_the_age_and_cost_of_each_layer(): void
    {
        $van = $this->warehouse();
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('10', MovementType::PurchaseReceipt, '5.00')]);
        $this->ledger->post('test', 2, 'R2', '2026-12-02', [$this->movement('10', MovementType::PurchaseReceipt, '8.00')]);
        // The van already holds newer stock, which must still be sold after the transferred stock.
        $this->ledger->post('test', 3, 'R3', '2026-12-03', [$this->movement('5', MovementType::PurchaseReceipt, '9.00', $van)]);

        $this->ledger->post('test', 4, 'T1', '2026-12-04', [
            $this->movement('-15', MovementType::TransferOut),
            new StockMovementData($this->product->id, $van->id, $van->defaultLocationId(), '15', MovementType::TransferIn, (int) $this->product->base_unit_id, '15', inheritCostFromIndex: 0),
        ]);
        [$sale] = $this->ledger->post('test', 5, 'S1', '2026-12-05', [$this->movement('-12', MovementType::SalesIssue, warehouse: $van)]);

        $this->assertSame('-66.0000', (string) $sale->total_cost);
        $this->assertSame([], app(InventoryReconciliationService::class)->reconcile()['layer_mismatches']);
    }

    public function test_a_return_goes_back_into_the_layers_of_the_sale(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('10', MovementType::PurchaseReceipt, '5.00')]);
        $this->ledger->post('test', 2, 'R2', '2026-12-02', [$this->movement('10', MovementType::PurchaseReceipt, '8.00')]);
        [$sale] = $this->ledger->post('test', 3, 'S1', '2026-12-03', [$this->movement('-15', MovementType::SalesIssue)]);
        $back = fn (string $quantity): StockMovementData => new StockMovementData($this->product->id, $this->warehouse->id, $this->warehouse->defaultLocationId(),
            $quantity, MovementType::SalesReturn, (int) $this->product->base_unit_id, $quantity, returnOfMovementId: (int) $sale->id);

        // Last taken comes back first: 5 at 8, then 2 at 5.
        [$first] = $this->ledger->post('test', 4, 'CN1', '2026-12-04', [$back('7')]);
        $this->assertSame('50.0000', (string) $first->total_cost);
        [$second] = $this->ledger->post('test', 5, 'CN2', '2026-12-05', [$back('8')]);
        $this->assertSame('40.0000', (string) $second->total_cost);
        $this->assertSame('130.0000', (string) $this->valuation()->total_value);

        $this->expectException(BusinessRuleException::class);
        $this->ledger->post('test', 6, 'CN3', '2026-12-06', [$back('1')]);
    }

    public function test_a_receipt_that_has_been_partly_sold_cannot_be_reversed(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('10', MovementType::PurchaseReceipt, '5.00')]);
        $this->ledger->post('test', 2, 'R2', '2026-12-02', [$this->movement('10', MovementType::PurchaseReceipt, '8.00')]);
        $this->ledger->post('test', 3, 'S1', '2026-12-03', [$this->movement('-1', MovementType::SalesIssue)]);

        try {
            $this->ledger->reverseSource('test', 1, '2026-12-04');
            $this->fail('A used layer was reversed.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('STOCK_ALREADY_USED', $exception->errorCode);
        }
    }

    public function test_the_same_source_cannot_be_posted_twice(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);

        $this->expectException(BusinessRuleException::class);
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);
    }

    public function test_reversal_restores_quantity_and_value_and_happens_once(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('10', MovementType::PurchaseReceipt, '12.50')]);
        $this->ledger->post('test', 2, 'S1', '2026-12-02', [$this->movement('-4', MovementType::SalesIssue)]);

        $this->ledger->reverseSource('test', 2, '2026-12-03');

        $this->assertSame('10.0000', (string) $this->valuation()->quantity);
        $this->assertSame('125.0000', (string) $this->valuation()->total_value);

        $this->expectException(BusinessRuleException::class);
        $this->ledger->reverseSource('test', 2, '2026-12-03');
    }

    public function test_stock_movements_are_append_only_at_database_level(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);

        foreach ([
            fn () => DB::table('stock_movements')->update(['quantity' => 500]),
            fn () => DB::table('stock_movements')->delete(),
        ] as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('Stock movement history was modified.');
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }
    }

    public function test_reconciliation_detects_a_projection_that_drifted_from_the_ledger(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);
        $reconciliation = app(InventoryReconciliationService::class);

        $this->assertSame([], $reconciliation->reconcile()['bucket_mismatches']);
        $this->assertSame([], $reconciliation->reconcile()['valuation_mismatches']);

        DB::table('inventory_balances')->where('product_id', $this->product->id)->update(['quantity_on_hand' => 7]);

        $result = $reconciliation->reconcile();
        $this->assertFalse($result['balanced']);
        $this->assertCount(1, $result['bucket_mismatches']);
    }

    public function test_reconciliation_compares_inventory_value_with_the_general_ledger(): void
    {
        $this->ledger->post('test', 1, 'R1', '2026-12-01', [$this->movement('5', MovementType::PurchaseReceipt, '10.00')]);

        $result = app(InventoryReconciliationService::class)->reconcile();

        $this->assertSame('50.00', $result['inventory_value']);
        $this->assertSame('0.00', $result['gl_inventory_balance']);
        $this->assertSame('50.00', $result['gl_difference']);
        $this->assertFalse($result['balanced']);
    }
}

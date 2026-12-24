<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockAdjustmentReason;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Stock adjustments (misc. receipts/issues, damage, expiry, write-off, opening stock).
 *
 * Posting writes stock movements and the matching journal in one transaction:
 *   increase:  Dr Inventory          Cr reason account (e.g. Inventory gain / Opening balance equity)
 *   decrease:  Dr reason account     Cr Inventory      (e.g. Damaged stock expense)
 */
class StockAdjustmentService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly UnitConversionService $units,
        private readonly InventoryLedgerService $ledger,
        private readonly InventoryAccountResolver $inventoryAccounts,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{branch_id: int, warehouse_id: int, stock_adjustment_reason_id: int, adjustment_date: string, notes?: string|null, items: array<array-key, array{product_id: int, unit_id: int, direction: string, quantity: string, unit_cost?: string|null, location_id?: int|null, batch_id?: int|null, batch_reference?: string|null, sale_prices?: list<array{price_list_id: int, unit_id: int, price: string}>, notes?: string|null}>}  $data
     */
    public function createDraft(array $data): StockAdjustment
    {
        return DB::transaction(function () use ($data): StockAdjustment {
            $warehouse = Warehouse::query()->findOrFail($data['warehouse_id']);
            $reason = StockAdjustmentReason::query()->findOrFail($data['stock_adjustment_reason_id']);

            $adjustment = StockAdjustment::query()->create([
                'adjustment_number' => $this->numbers->next('stock_adjustment', $data['adjustment_date'], $data['branch_id']),
                'branch_id' => $data['branch_id'],
                'warehouse_id' => $warehouse->id,
                'stock_adjustment_reason_id' => $reason->id,
                'adjustment_date' => $data['adjustment_date'],
                'status' => StockDocumentStatus::Draft,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach (array_values($data['items']) as $index => $item) {
                if ($reason->direction !== 'both' && $reason->direction !== ($item['direction'] === 'in' ? 'increase' : 'decrease')) {
                    throw new BusinessRuleException('ADJUSTMENT_DIRECTION_NOT_ALLOWED', "Reason {$reason->code} does not allow '{$item['direction']}' lines.");
                }

                $product = Product::query()->findOrFail($item['product_id']);
                $factor = $this->units->factorToBase($product, (int) $item['unit_id']);

                $adjustment->items()->create([
                    'line_number' => $index + 1,
                    'product_id' => $product->id,
                    'location_id' => $item['location_id'] ?? $warehouse->defaultLocationId(),
                    'batch_id' => $item['batch_id'] ?? null,
                    'batch_reference' => $item['batch_reference'] ?? null,
                    'sale_prices' => $item['sale_prices'] ?? null,
                    'direction' => $item['direction'],
                    'unit_id' => $item['unit_id'],
                    'quantity' => $item['quantity'],
                    'conversion_factor' => $factor,
                    'base_quantity' => (string) Decimal::quantity(Decimal::of($item['quantity'])->multipliedBy($factor)),
                    'unit_cost' => $item['unit_cost'] ?? 0,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            $this->auditLogger->record('stock_adjustment_created', 'inventory', $adjustment, newValues: ['number' => $adjustment->adjustment_number]);

            return $adjustment;
        });
    }

    public function post(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment): StockAdjustment {
            /** @var StockAdjustment $locked */
            $locked = StockAdjustment::query()->with(['items', 'reason', 'warehouse'])->lockForUpdate()->findOrFail($adjustment->id);
            if ($locked->status !== StockDocumentStatus::Draft) {
                throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "Adjustment {$locked->adjustment_number} is already {$locked->status->value}.", status: 409);
            }
            if ($locked->items->isEmpty()) {
                throw new BusinessRuleException('DOCUMENT_EMPTY', 'The adjustment has no lines.');
            }

            $movements = $locked->items->map(function ($item) use ($locked): StockMovementData {
                $inbound = $item->direction === 'in';
                $baseQuantity = Decimal::of($item->base_quantity);

                return new StockMovementData(
                    productId: (int) $item->product_id,
                    warehouseId: (int) $locked->warehouse_id,
                    locationId: (int) $item->location_id,
                    quantity: (string) ($inbound ? $baseQuantity : $baseQuantity->negated()),
                    movementType: $inbound ? MovementType::AdjustmentIn : MovementType::AdjustmentOut,
                    enteredUnitId: (int) $item->unit_id,
                    enteredQuantity: (string) ($inbound ? $item->quantity : Decimal::of($item->quantity)->negated()),
                    conversionFactor: (string) $item->conversion_factor,
                    unitCost: $inbound && Decimal::of($item->unit_cost)->isPositive()
                        ? (string) Decimal::cost(Decimal::divide($item->unit_cost, $item->conversion_factor, 6))
                        : null,
                    batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                    sourceLineId: (int) $item->id,
                    batchReference: $item->batch_reference,
                    salePrices: $item->sale_prices ?? [],
                );
            })->all();

            $posted = $this->ledger->post(StockAdjustment::SOURCE_TYPE, $locked->id, $locked->adjustment_number, $locked->adjustment_date->toDateString(), $movements);

            $netValue = BigDecimal::zero();
            foreach ($posted as $index => $movement) {
                $item = $locked->items[$index];
                $item->forceFill(['unit_cost' => (string) $movement->unit_cost, 'total_cost' => (string) Decimal::value(Decimal::of($movement->total_cost)->abs())])->save();
                $netValue = $netValue->plus($movement->total_cost);
            }

            $this->postJournal($locked, $netValue);

            $locked->forceFill([
                'status' => StockDocumentStatus::Posted,
                'total_value' => (string) Decimal::value($netValue),
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ])->save();

            $this->auditLogger->record('stock_adjustment_posted', 'inventory', $locked, newValues: [
                'number' => $locked->adjustment_number,
                'net_value' => (string) Decimal::money($netValue),
            ]);

            return $locked;
        });
    }

    private function postJournal(StockAdjustment $adjustment, BigDecimal $netValue): void
    {
        $amount = Decimal::money($netValue);
        if ($amount->isZero()) {
            return;
        }

        $inventoryAccountId = $this->inventoryAccounts->forWarehouse($adjustment->warehouse);
        $reasonAccountId = (int) $adjustment->reason->account_id;
        $dimensions = ['warehouse_id' => (int) $adjustment->warehouse_id];
        $narration = "Stock adjustment {$adjustment->adjustment_number} ({$adjustment->reason->name})";

        $lines = $amount->isPositive()
            ? [JournalLineData::debit($inventoryAccountId, $amount, $narration, $dimensions), JournalLineData::credit($reasonAccountId, $amount, $narration, $dimensions)]
            : [JournalLineData::debit($reasonAccountId, $amount->abs(), $narration, $dimensions), JournalLineData::credit($inventoryAccountId, $amount->abs(), $narration, $dimensions)];

        $this->journals->post(new JournalEntryData(
            branchId: (int) $adjustment->branch_id,
            entryDate: $adjustment->adjustment_date->toDateString(),
            source: JournalSource::InventoryAdjustment,
            narration: $narration,
            lines: $lines,
            sourceType: StockAdjustment::SOURCE_TYPE,
            sourceId: (int) $adjustment->id,
            sourceEvent: 'posting',
            sourceReference: $adjustment->adjustment_number,
        ));
    }
}

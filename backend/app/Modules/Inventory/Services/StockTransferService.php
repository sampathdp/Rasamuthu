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
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Warehouse-to-warehouse transfers, including representative loading and unloading.
 *
 * Stock leaves the source at its weighted-average cost and enters the destination at that
 * same cost. A journal is posted only when the two warehouses use different inventory GL
 * accounts; otherwise the total inventory value is unchanged.
 */
class StockTransferService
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
     * @param  array{branch_id: int, source_warehouse_id: int, destination_warehouse_id: int, transfer_date: string, transfer_type?: string, notes?: string|null, items: array<array-key, array{product_id: int, unit_id: int, quantity: string, batch_id?: int|null}>}  $data
     */
    public function createDraft(array $data): StockTransfer
    {
        if ((int) $data['source_warehouse_id'] === (int) $data['destination_warehouse_id']) {
            throw new BusinessRuleException('SAME_WAREHOUSE', 'Source and destination warehouses must differ.');
        }

        return DB::transaction(function () use ($data): StockTransfer {
            $source = Warehouse::query()->findOrFail($data['source_warehouse_id']);
            $destination = Warehouse::query()->findOrFail($data['destination_warehouse_id']);

            $transfer = StockTransfer::query()->create([
                'transfer_number' => $this->numbers->next('stock_transfer', $data['transfer_date'], $data['branch_id']),
                'transfer_type' => $data['transfer_type'] ?? 'standard',
                'branch_id' => $data['branch_id'],
                'source_warehouse_id' => $source->id,
                'destination_warehouse_id' => $destination->id,
                'transfer_date' => $data['transfer_date'],
                'status' => StockDocumentStatus::Draft,
                'notes' => $data['notes'] ?? null,
            ]);

            $sourceLocation = $source->defaultLocationId();
            $destinationLocation = $destination->defaultLocationId();

            foreach (array_values($data['items']) as $index => $item) {
                $product = Product::query()->findOrFail($item['product_id']);
                $factor = $this->units->factorToBase($product, (int) $item['unit_id']);
                $transfer->items()->create([
                    'line_number' => $index + 1,
                    'product_id' => $product->id,
                    'source_location_id' => $sourceLocation,
                    'destination_location_id' => $destinationLocation,
                    'batch_id' => $item['batch_id'] ?? null,
                    'unit_id' => $item['unit_id'],
                    'quantity' => $item['quantity'],
                    'conversion_factor' => $factor,
                    'base_quantity' => (string) Decimal::quantity(Decimal::of($item['quantity'])->multipliedBy($factor)),
                ]);
            }

            return $transfer;
        });
    }

    public function post(StockTransfer $transfer): StockTransfer
    {
        return DB::transaction(function () use ($transfer): StockTransfer {
            /** @var StockTransfer $locked */
            $locked = StockTransfer::query()->with(['items', 'sourceWarehouse', 'destinationWarehouse'])->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->status !== StockDocumentStatus::Draft) {
                throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "Transfer {$locked->transfer_number} is already {$locked->status->value}.", status: 409);
            }

            $date = $locked->transfer_date->toDateString();
            $items = $locked->items->values();
            $movements = [];
            foreach ($items as $item) {
                $movements[] = new StockMovementData(
                    productId: (int) $item->product_id,
                    warehouseId: (int) $locked->source_warehouse_id,
                    locationId: (int) $item->source_location_id,
                    quantity: (string) Decimal::of($item->base_quantity)->negated(),
                    movementType: MovementType::TransferOut,
                    enteredUnitId: (int) $item->unit_id,
                    enteredQuantity: (string) Decimal::of($item->quantity)->negated(),
                    conversionFactor: (string) $item->conversion_factor,
                    batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                    sourceLineId: (int) $item->id,
                    counterpartWarehouseId: (int) $locked->destination_warehouse_id,
                );
            }
            foreach ($items as $index => $item) {
                $movements[] = new StockMovementData(
                    productId: (int) $item->product_id,
                    warehouseId: (int) $locked->destination_warehouse_id,
                    locationId: (int) $item->destination_location_id,
                    quantity: (string) $item->base_quantity,
                    movementType: MovementType::TransferIn,
                    enteredUnitId: (int) $item->unit_id,
                    enteredQuantity: (string) $item->quantity,
                    conversionFactor: (string) $item->conversion_factor,
                    batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                    sourceLineId: (int) $item->id,
                    counterpartWarehouseId: (int) $locked->source_warehouse_id,
                    inheritCostFromIndex: $index,
                );
            }

            // One ledger call: both warehouses are locked together in sorted order (no deadlocks).
            $posted = $this->ledger->post(StockTransfer::SOURCE_TYPE, $locked->id, $locked->transfer_number, $date, $movements);

            $totalValue = BigDecimal::zero();
            foreach ($items as $index => $item) {
                $value = Decimal::of($posted[$index]->total_cost)->abs();
                $totalValue = $totalValue->plus($value);
                $item->forceFill(['unit_cost' => (string) $posted[$index]->unit_cost, 'total_cost' => (string) Decimal::value($value)])->save();
            }

            $this->postJournalIfAccountsDiffer($locked, $totalValue);

            $locked->forceFill(['status' => StockDocumentStatus::Posted, 'posted_at' => now(), 'posted_by' => Auth::id()])->save();
            $this->auditLogger->record('stock_transfer_posted', 'inventory', $locked, newValues: [
                'number' => $locked->transfer_number,
                'from' => $locked->sourceWarehouse->code,
                'to' => $locked->destinationWarehouse->code,
                'value' => (string) Decimal::money($totalValue),
            ]);

            return $locked;
        });
    }

    private function postJournalIfAccountsDiffer(StockTransfer $transfer, BigDecimal $value): void
    {
        $fromAccount = $this->inventoryAccounts->forWarehouse($transfer->sourceWarehouse);
        $toAccount = $this->inventoryAccounts->forWarehouse($transfer->destinationWarehouse);
        $amount = Decimal::money($value);

        if ($fromAccount === $toAccount || $amount->isZero()) {
            return;
        }

        $narration = "Stock transfer {$transfer->transfer_number}";
        $this->journals->post(new JournalEntryData(
            branchId: (int) $transfer->branch_id,
            entryDate: $transfer->transfer_date->toDateString(),
            source: JournalSource::StockTransfer,
            narration: $narration,
            lines: [
                JournalLineData::debit($toAccount, $amount, $narration, ['warehouse_id' => (int) $transfer->destination_warehouse_id]),
                JournalLineData::credit($fromAccount, $amount, $narration, ['warehouse_id' => (int) $transfer->source_warehouse_id]),
            ],
            sourceType: StockTransfer::SOURCE_TYPE,
            sourceId: (int) $transfer->id,
            sourceEvent: 'posting',
            sourceReference: $transfer->transfer_number,
        ));
    }
}

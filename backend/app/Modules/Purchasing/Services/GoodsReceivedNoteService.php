<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Accounting\Data\JournalEntryData;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Accounting\Services\JournalPostingService;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Inventory\Services\InventoryAccountResolver;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Goods received notes. The single writer for GRN documents.
 *
 * Posting writes purchase-receipt stock movements at the received cost and the matching
 * journal in one transaction:
 *   Dr Inventory (warehouse account)   Cr Goods received not invoiced
 * Supplier tax and the payable are recognised later, on the purchase invoice.
 */
class GoodsReceivedNoteService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly UnitConversionService $units,
        private readonly InventoryLedgerService $ledger,
        private readonly InventoryAccountResolver $inventoryAccounts,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{supplier_id: int, warehouse_id: int, received_date: string, supplier_delivery_reference?: string|null, notes?: string|null, items: array<array-key, array{product_id: int, unit_id?: int|null, quantity: string, unit_cost: string}>}  $data
     */
    public function createDraft(array $data): GoodsReceivedNote
    {
        return DB::transaction(function () use ($data): GoodsReceivedNote {
            $warehouse = $this->receivingWarehouse($data['warehouse_id']);

            $grn = GoodsReceivedNote::query()->create([
                'grn_number' => $this->numbers->next('goods_received_note', $data['received_date'], (int) $warehouse->branch_id),
                'branch_id' => $warehouse->branch_id,
                'supplier_id' => $data['supplier_id'],
                'warehouse_id' => $warehouse->id,
                'received_date' => $data['received_date'],
                'supplier_delivery_reference' => $data['supplier_delivery_reference'] ?? null,
                'status' => StockDocumentStatus::Draft,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->writeItems($grn, $warehouse, $data['items']);

            $this->auditLogger->record('goods_received_note_created', 'purchasing', $grn, newValues: [
                'number' => $grn->grn_number,
                'total_cost' => (string) Decimal::money($grn->total_cost),
            ]);

            return $grn;
        });
    }

    /**
     * Replaces the header and lines of a draft. Posted and cancelled notes cannot change.
     *
     * @param  array{supplier_id: int, warehouse_id: int, received_date: string, supplier_delivery_reference?: string|null, notes?: string|null, items: array<array-key, array{product_id: int, unit_id?: int|null, quantity: string, unit_cost: string}>}  $data
     */
    public function updateDraft(GoodsReceivedNote $grn, array $data): GoodsReceivedNote
    {
        return DB::transaction(function () use ($grn, $data): GoodsReceivedNote {
            $locked = $this->lockDraft($grn);
            $warehouse = $this->receivingWarehouse($data['warehouse_id']);

            if ((int) $warehouse->branch_id !== (int) $locked->branch_id) {
                throw new BusinessRuleException('BRANCH_MISMATCH', 'A draft GRN cannot move to a warehouse of another branch. Cancel it and create a new one.');
            }

            $locked->forceFill([
                'supplier_id' => $data['supplier_id'],
                'warehouse_id' => $warehouse->id,
                'received_date' => $data['received_date'],
                'supplier_delivery_reference' => $data['supplier_delivery_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ])->save();

            $locked->items()->delete();
            $this->writeItems($locked, $warehouse, $data['items']);

            $this->auditLogger->record('goods_received_note_updated', 'purchasing', $locked, newValues: [
                'number' => $locked->grn_number,
                'total_cost' => (string) Decimal::money($locked->total_cost),
            ]);

            return $locked;
        });
    }

    public function post(GoodsReceivedNote $grn): GoodsReceivedNote
    {
        return DB::transaction(function () use ($grn): GoodsReceivedNote {
            $locked = $this->lockDraft($grn);
            $locked->load(['items', 'warehouse']);
            if ($locked->items->isEmpty()) {
                throw new BusinessRuleException('DOCUMENT_EMPTY', 'The GRN has no lines.');
            }

            $movements = $locked->items->map(fn ($item): StockMovementData => new StockMovementData(
                productId: (int) $item->product_id,
                warehouseId: (int) $locked->warehouse_id,
                locationId: (int) $item->location_id,
                quantity: (string) $item->base_quantity,
                movementType: MovementType::PurchaseReceipt,
                enteredUnitId: (int) $item->unit_id,
                enteredQuantity: (string) $item->quantity,
                conversionFactor: (string) $item->conversion_factor,
                unitCost: (string) Decimal::cost(Decimal::divide($item->unit_cost, $item->conversion_factor, 6)),
                batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                sourceLineId: (int) $item->id,
            ))->all();

            $posted = $this->ledger->post(GoodsReceivedNote::SOURCE_TYPE, $locked->id, $locked->grn_number, $locked->received_date->toDateString(), $movements);

            $totalCost = BigDecimal::zero();
            foreach ($posted as $index => $movement) {
                $lineCost = Decimal::value($movement->total_cost);
                $locked->items[$index]->forceFill(['total_cost' => (string) $lineCost])->save();
                $totalCost = $totalCost->plus($lineCost);
            }

            $this->postJournal($locked, $totalCost);

            $locked->forceFill([
                'status' => StockDocumentStatus::Posted,
                'total_cost' => (string) Decimal::value($totalCost),
                'posted_at' => now(),
                'posted_by' => Auth::id(),
            ])->save();

            $this->auditLogger->record('goods_received_note_posted', 'purchasing', $locked, newValues: [
                'number' => $locked->grn_number,
                'total_cost' => (string) Decimal::money($totalCost),
            ]);

            return $locked;
        });
    }

    public function cancelDraft(GoodsReceivedNote $grn, string $reason): GoodsReceivedNote
    {
        return DB::transaction(function () use ($grn, $reason): GoodsReceivedNote {
            $locked = $this->lockDraft($grn);
            $locked->forceFill(['status' => StockDocumentStatus::Cancelled])->save();
            $this->auditLogger->record('goods_received_note_cancelled', 'purchasing', $locked, ['status' => 'draft'], ['status' => 'cancelled'], $reason);

            return $locked;
        });
    }

    private function lockDraft(GoodsReceivedNote $grn): GoodsReceivedNote
    {
        /** @var GoodsReceivedNote $locked */
        $locked = GoodsReceivedNote::query()->lockForUpdate()->findOrFail($grn->id);
        if ($locked->status !== StockDocumentStatus::Draft) {
            throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "GRN {$locked->grn_number} is already {$locked->status->value}.", status: 409);
        }

        return $locked;
    }

    private function receivingWarehouse(int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::query()->findOrFail($warehouseId);
        if (! $warehouse->is_active) {
            throw new BusinessRuleException('WAREHOUSE_NOT_ACTIVE', "Warehouse {$warehouse->code} is not active.");
        }
        if (! $warehouse->warehouse_type->canReceivePurchases()) {
            throw new BusinessRuleException('WAREHOUSE_CANNOT_RECEIVE_PURCHASES', "Warehouse {$warehouse->code} cannot receive purchased materials. Choose a raw material or general store.");
        }

        return $warehouse;
    }

    /**
     * Writes the lines and the draft total (quantity x entered unit cost). Posting replaces
     * the line totals with the values the inventory ledger recorded.
     *
     * @param  array<array-key, array{product_id: int, unit_id?: int|null, quantity: string, unit_cost: string}>  $items
     */
    private function writeItems(GoodsReceivedNote $grn, Warehouse $warehouse, array $items): void
    {
        $locationId = $warehouse->defaultLocationId();
        $total = BigDecimal::zero();

        foreach (array_values($items) as $index => $item) {
            $product = Product::query()->findOrFail($item['product_id']);
            if (! $product->is_purchasable || ! $product->is_stock_tracked) {
                throw new BusinessRuleException('PRODUCT_NOT_PURCHASABLE', "Product {$product->code} cannot be received into stock.");
            }
            if (! $product->product_type->isReceivableOnGrn()) {
                throw new BusinessRuleException('PRODUCT_TYPE_NOT_RECEIVABLE', "Product {$product->code} is a {$product->product_type->value} item. Only raw and packaging materials are received on a GRN.");
            }

            $unitId = (int) ($item['unit_id'] ?? $product->base_unit_id);
            $factor = $this->units->factorToBase($product, $unitId);
            $lineCost = Decimal::value(Decimal::of($item['quantity'])->multipliedBy($item['unit_cost']));

            $grn->items()->create([
                'line_number' => $index + 1,
                'product_id' => $product->id,
                'location_id' => $locationId,
                'unit_id' => $unitId,
                'quantity' => $item['quantity'],
                'conversion_factor' => $factor,
                'base_quantity' => (string) Decimal::quantity(Decimal::of($item['quantity'])->multipliedBy($factor)),
                'unit_cost' => $item['unit_cost'],
                'total_cost' => (string) $lineCost,
            ]);
            $total = $total->plus($lineCost);
        }

        $grn->forceFill(['total_cost' => (string) Decimal::value($total)])->save();
    }

    private function postJournal(GoodsReceivedNote $grn, BigDecimal $totalCost): void
    {
        $amount = Decimal::money($totalCost);
        if ($amount->isZero()) {
            return;
        }

        $inventoryAccountId = $this->inventoryAccounts->forWarehouse($grn->warehouse);
        $clearingAccountId = $this->accounts->idFor(AccountMappingKey::GoodsReceivedNotInvoiced);
        $dimensions = ['warehouse_id' => (int) $grn->warehouse_id];
        $narration = "Goods received {$grn->grn_number}";

        $this->journals->post(new JournalEntryData(
            branchId: (int) $grn->branch_id,
            entryDate: $grn->received_date->toDateString(),
            source: JournalSource::GoodsReceipt,
            narration: $narration,
            lines: [
                JournalLineData::debit($inventoryAccountId, $amount, $narration, $dimensions),
                JournalLineData::credit($clearingAccountId, $amount, $narration, $dimensions),
            ],
            sourceType: GoodsReceivedNote::SOURCE_TYPE,
            sourceId: (int) $grn->id,
            sourceEvent: 'posting',
            sourceReference: $grn->grn_number,
        ));
    }
}

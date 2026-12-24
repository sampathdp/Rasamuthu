<?php

namespace App\Modules\Production\Services;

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
use App\Modules\Pricing\Services\PriceResolutionService;
use App\Modules\Production\Models\ProductionEntry;
use App\Modules\Production\Models\ProductionEntryItem;
use App\Modules\Production\Models\ProductionEntryItemPrice;
use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Production entries. The single writer for production entry documents.
 *
 * Posting writes production-receipt stock movements at the entered cost and the matching
 * journal in one transaction:
 *   Dr Inventory (warehouse account)   Cr Work in progress
 * Materials consumed are not linked yet, so work in progress carries the credit until the
 * Phase 2 material issue (Dr WIP, Cr raw materials) is built
 * (docs/future/PHASE2_MANUFACTURING_DESIGN.md).
 */
class ProductionEntryService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly UnitConversionService $units,
        private readonly InventoryLedgerService $ledger,
        private readonly InventoryAccountResolver $inventoryAccounts,
        private readonly AccountResolver $accounts,
        private readonly JournalPostingService $journals,
        private readonly AuditLogger $auditLogger,
        private readonly PriceResolutionService $priceResolution,
    ) {}

    /**
     * @param  array{warehouse_id: int, production_date: string, batch_reference?: string|null, notes?: string|null, items: array<array-key, array{product_id: int, unit_id?: int|null, quantity: string, unit_cost: string, prices?: array<int, string|null>}>}  $data
     */
    public function createDraft(array $data): ProductionEntry
    {
        return DB::transaction(function () use ($data): ProductionEntry {
            $warehouse = $this->producingWarehouse($data['warehouse_id']);

            $entry = ProductionEntry::query()->create([
                'entry_number' => $this->numbers->next('production_entry', $data['production_date'], (int) $warehouse->branch_id),
                'branch_id' => $warehouse->branch_id,
                'warehouse_id' => $warehouse->id,
                'production_date' => $data['production_date'],
                'batch_reference' => $data['batch_reference'] ?? null,
                'status' => StockDocumentStatus::Draft,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->writeItems($entry, $warehouse, $data['items']);

            $this->auditLogger->record('production_entry_created', 'production', $entry, newValues: [
                'number' => $entry->entry_number,
                'total_cost' => (string) Decimal::money($entry->total_cost),
            ]);

            return $entry;
        });
    }

    /**
     * Replaces the header and lines of a draft. Posted and cancelled entries cannot change.
     *
     * @param  array{warehouse_id: int, production_date: string, batch_reference?: string|null, notes?: string|null, items: array<array-key, array{product_id: int, unit_id?: int|null, quantity: string, unit_cost: string, prices?: array<int, string|null>}>}  $data
     */
    public function updateDraft(ProductionEntry $entry, array $data): ProductionEntry
    {
        return DB::transaction(function () use ($entry, $data): ProductionEntry {
            $locked = $this->lockDraft($entry);
            $warehouse = $this->producingWarehouse($data['warehouse_id']);

            if ((int) $warehouse->branch_id !== (int) $locked->branch_id) {
                throw new BusinessRuleException('BRANCH_MISMATCH', 'A draft production entry cannot move to a warehouse of another branch. Cancel it and create a new one.');
            }

            $locked->forceFill([
                'warehouse_id' => $warehouse->id,
                'production_date' => $data['production_date'],
                'batch_reference' => $data['batch_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ])->save();

            $previousPrices = $this->pricesByProduct($locked);
            $locked->items()->delete();
            $this->writeItems($locked, $warehouse, $data['items'], $previousPrices);

            $this->auditLogger->record('production_entry_updated', 'production', $locked, newValues: [
                'number' => $locked->entry_number,
                'total_cost' => (string) Decimal::money($locked->total_cost),
            ]);

            return $locked;
        });
    }

    public function post(ProductionEntry $entry): ProductionEntry
    {
        return DB::transaction(function () use ($entry): ProductionEntry {
            $locked = $this->lockDraft($entry);
            $locked->load(['items.prices', 'warehouse']);
            if ($locked->items->isEmpty()) {
                throw new BusinessRuleException('DOCUMENT_EMPTY', 'The production entry has no lines.');
            }

            $movements = $locked->items->map(fn ($item): StockMovementData => new StockMovementData(
                productId: (int) $item->product_id,
                warehouseId: (int) $locked->warehouse_id,
                locationId: (int) $item->location_id,
                quantity: (string) $item->base_quantity,
                movementType: MovementType::ProductionReceipt,
                enteredUnitId: (int) $item->unit_id,
                enteredQuantity: (string) $item->quantity,
                conversionFactor: (string) $item->conversion_factor,
                unitCost: (string) Decimal::cost(Decimal::divide($item->unit_cost, $item->conversion_factor, 6)),
                batchId: $item->batch_id !== null ? (int) $item->batch_id : null,
                sourceLineId: (int) $item->id,
                batchReference: $locked->batch_reference,
                salePrices: array_values($item->prices->map(fn (ProductionEntryItemPrice $price): array => [
                    'price_list_id' => (int) $price->price_list_id, 'unit_id' => (int) $item->unit_id, 'price' => (string) $price->price,
                ])->all()),
            ))->all();

            $posted = $this->ledger->post(ProductionEntry::SOURCE_TYPE, $locked->id, $locked->entry_number, $locked->production_date->toDateString(), $movements);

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

            $this->auditLogger->record('production_entry_posted', 'production', $locked, newValues: [
                'number' => $locked->entry_number,
                'total_cost' => (string) Decimal::money($totalCost),
            ]);

            return $locked;
        });
    }

    public function cancelDraft(ProductionEntry $entry, string $reason): ProductionEntry
    {
        return DB::transaction(function () use ($entry, $reason): ProductionEntry {
            $locked = $this->lockDraft($entry);
            $locked->forceFill(['status' => StockDocumentStatus::Cancelled])->save();
            $this->auditLogger->record('production_entry_cancelled', 'production', $locked, ['status' => 'draft'], ['status' => 'cancelled'], $reason);

            return $locked;
        });
    }

    private function lockDraft(ProductionEntry $entry): ProductionEntry
    {
        /** @var ProductionEntry $locked */
        $locked = ProductionEntry::query()->lockForUpdate()->findOrFail($entry->id);
        if ($locked->status !== StockDocumentStatus::Draft) {
            throw new BusinessRuleException('DOCUMENT_NOT_DRAFT', "Production entry {$locked->entry_number} is already {$locked->status->value}.", status: 409);
        }

        return $locked;
    }

    private function producingWarehouse(int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::query()->findOrFail($warehouseId);
        if (! $warehouse->is_active) {
            throw new BusinessRuleException('WAREHOUSE_NOT_ACTIVE', "Warehouse {$warehouse->code} is not active.");
        }
        if (! $warehouse->warehouse_type->canReceiveProduction()) {
            throw new BusinessRuleException('WAREHOUSE_CANNOT_RECEIVE_PRODUCTION', "Warehouse {$warehouse->code} cannot receive production output. Choose a finished goods, packing, work in progress or general store.");
        }

        return $warehouse;
    }

    /**
     * Writes the lines and the draft total (quantity x entered unit cost). Posting replaces
     * the line totals with the values the inventory ledger recorded.
     *
     * @param  array<string, array<int, string>>  $previousPrices  see pricesByProduct()
     * @param  array<array-key, array{product_id: int, unit_id?: int|null, quantity: string, unit_cost: string, prices?: array<int, string|null>}>  $items
     */
    private function writeItems(ProductionEntry $entry, Warehouse $warehouse, array $items, array $previousPrices = []): void
    {
        $locationId = $warehouse->defaultLocationId();
        $total = BigDecimal::zero();

        foreach (array_values($items) as $index => $item) {
            $product = Product::query()->findOrFail($item['product_id']);
            if (! $product->is_stock_tracked) {
                throw new BusinessRuleException('PRODUCT_NOT_STOCK_TRACKED', "Product {$product->code} is not stock tracked.");
            }
            if (! $product->product_type->isProducible()) {
                throw new BusinessRuleException('PRODUCT_TYPE_NOT_PRODUCIBLE', "Product {$product->code} is a {$product->product_type->value} item. Only finished and semi-finished goods are recorded as production.");
            }

            $unitId = (int) ($item['unit_id'] ?? $product->base_unit_id);
            $factor = $this->units->factorToBase($product, $unitId);
            $lineCost = Decimal::value(Decimal::of($item['quantity'])->multipliedBy($item['unit_cost']));

            $line = $entry->items()->create([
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
            $this->writePrices($line, $entry->production_date->toDateString(), $item['prices'] ?? [], $previousPrices[$product->id.':'.$unitId] ?? []);
            $total = $total->plus($lineCost);
        }

        $entry->forceFill(['total_cost' => (string) Decimal::value($total)])->save();
    }

    /**
     * The prices already on a draft, keyed by "product id:unit id", then price list id.
     *
     * @return array<string, array<int, string>>
     */
    private function pricesByProduct(ProductionEntry $entry): array
    {
        return $entry->items()->with('prices')->get()->mapWithKeys(fn (ProductionEntryItem $item): array => [
            $item->product_id.':'.$item->unit_id => $item->prices->mapWithKeys(fn (ProductionEntryItemPrice $price): array => [$price->price_list_id => $price->price])->all(),
        ])->all();
    }

    /**
     * Stores the batch sale price for every active price list. A list that is not supplied keeps
     * the draft's price, or takes the list's price on the production date. Only a user with
     * "pricing.manage" may set any other price.
     *
     * @param  array<int, string|null>  $supplied  price list id => price
     * @param  array<int, string>  $previous  price list id => price
     */
    private function writePrices(ProductionEntryItem $line, string $date, array $supplied, array $previous): void
    {
        $mayManage = Auth::user()?->hasPermission('pricing.manage') ?? false;
        $lists = PriceList::query()->where('is_active', true)->where('currency_code', config('erp.base_currency'))->orderBy('id')->pluck('id');

        foreach ($lists as $listId) {
            $current = $previous[$listId] ?? null;
            if ($current === null) {
                $records = $this->priceResolution->activePricesOn((int) $listId, (int) $line->product_id, (int) $line->unit_id, $date);
                $current = count($records) === 1 ? (string) $records[0]->price : null;
            }

            $price = $current;
            if (array_key_exists($listId, $supplied)) {
                $requested = $supplied[$listId];
                $changed = $requested !== null && ($current === null || ! Decimal::of($requested)->isEqualTo($current));
                if ($changed && ! $mayManage) {
                    throw new BusinessRuleException('PRICE_CHANGE_NOT_ALLOWED', 'You are not allowed to change sale prices.', status: 403);
                }
                $price = $mayManage ? $requested : $current;
            }

            if ($price !== null) {
                $line->prices()->create(['price_list_id' => $listId, 'price' => $price]);
            }
        }
    }

    private function postJournal(ProductionEntry $entry, BigDecimal $totalCost): void
    {
        $amount = Decimal::money($totalCost);
        if ($amount->isZero()) {
            return;
        }

        $inventoryAccountId = $this->inventoryAccounts->forWarehouse($entry->warehouse);
        $wipAccountId = $this->accounts->idFor(AccountMappingKey::WorkInProgress);
        $dimensions = ['warehouse_id' => (int) $entry->warehouse_id];
        $narration = "Production {$entry->entry_number}";

        $this->journals->post(new JournalEntryData(
            branchId: (int) $entry->branch_id,
            entryDate: $entry->production_date->toDateString(),
            source: JournalSource::Manufacturing,
            narration: $narration,
            lines: [
                JournalLineData::debit($inventoryAccountId, $amount, $narration, $dimensions),
                JournalLineData::credit($wipAccountId, $amount, $narration, $dimensions),
            ],
            sourceType: ProductionEntry::SOURCE_TYPE,
            sourceId: (int) $entry->id,
            sourceEvent: 'posting',
            sourceReference: $entry->entry_number,
        ));
    }
}

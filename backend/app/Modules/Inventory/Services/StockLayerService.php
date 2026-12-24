<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Data\LayerPart;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Models\StockLayer;
use App\Modules\Inventory\Models\StockLayerEntry;
use App\Modules\Inventory\Models\StockMovement;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * FIFO layers. Only InventoryLedgerService calls this, inside its transaction and after it has
 * locked the product/warehouse valuation row, which serialises all work on the same layers.
 *
 * plan() decides which layers a movement touches and what it costs; record() writes that once the
 * movement exists.
 *
 * Stock sold beyond what was held is a layer with a negative remaining quantity. The next stock to
 * arrive fills it first.
 */
class StockLayerService
{
    /**
     * @param  StockMovement|null  $transferredFrom  the outbound half of a transfer
     * @param  BigDecimal  $fallbackCost  cost of a receipt that does not state one, and of a shortfall
     * @param  bool  $mayBeShort  the caller has already checked the shortfall against its limit
     * @return list<LayerPart>
     */
    public function plan(StockMovementData $movement, BigDecimal $quantity, string $movementDate, BigDecimal $fallbackCost, ?StockMovement $transferredFrom, bool $mayBeShort = false): array
    {
        if ($movement->movementType === MovementType::Reversal) {
            return $this->reversal($movement, $quantity);
        }
        if ($quantity->isNegative()) {
            return $this->consume($movement, $quantity->negated(), $mayBeShort ? $fallbackCost : null, $movementDate);
        }
        if ($transferredFrom !== null) {
            return $this->fillShortfalls($movement, $this->transferred($movement, $transferredFrom));
        }
        if ($movement->returnOfMovementId !== null) {
            $returned = $this->returned($movement->returnOfMovementId, $quantity);
            if ($returned !== []) {
                return $returned;
            }
            // Sold before layers existed: the goods start a layer of the sale's age.
            $movementDate = (string) StockMovement::query()->findOrFail($movement->returnOfMovementId)->movement_date->toDateString();
        }

        $cost = $movement->unitCost !== null ? Decimal::cost($movement->unitCost) : $fallbackCost;

        return $this->fillShortfalls($movement, [$this->newLayer($movement, $quantity, Decimal::value($quantity->multipliedBy($cost)), $cost, $movementDate, $movement->batchReference, $movement->salePrices)]);
    }

    /**
     * @param  list<LayerPart>  $parts
     */
    public function record(StockMovement $movement, array $parts): void
    {
        foreach ($parts as $part) {
            $layer = $part->layer;
            $layer->forceFill([
                'remaining_quantity' => (string) Decimal::quantity(Decimal::of($layer->remaining_quantity ?? 0)->plus($part->quantity)),
                'remaining_value' => (string) Decimal::value(Decimal::of($layer->remaining_value ?? 0)->plus($part->value)),
            ])->save();

            if ($part->prices !== []) {
                DB::table('stock_layer_prices')->insert(array_map(fn (array $price): array => ['stock_layer_id' => $layer->id] + $price, $part->prices));
            }

            StockLayerEntry::query()->create([
                'stock_movement_id' => $movement->id, 'stock_layer_id' => $layer->id,
                'quantity' => (string) Decimal::quantity($part->quantity), 'value' => (string) Decimal::value($part->value),
            ]);

            $part->returnOf?->forceFill([
                'returned_quantity' => (string) Decimal::quantity(Decimal::of($part->returnOf->returned_quantity)->plus($part->quantity)),
                'returned_value' => (string) Decimal::value(Decimal::of($part->returnOf->returned_value)->plus($part->value)),
            ])->save();
        }
    }

    /**
     * Oldest first. Without a $shortCost the layers must cover everything wanted.
     *
     * @return list<LayerPart>
     */
    private function consume(StockMovementData $movement, BigDecimal $wanted, ?BigDecimal $shortCost = null, ?string $date = null): array
    {
        $layers = StockLayer::query()
            ->where('product_id', $movement->productId)
            ->where('warehouse_id', $movement->warehouseId)
            ->when($movement->batchId !== null, fn ($query) => $query->where('batch_id', $movement->batchId))
            ->where('remaining_quantity', '>', 0)
            ->orderBy('layer_date')->orderBy('id')
            ->lockForUpdate()
            ->get();

        $parts = [];
        foreach ($layers as $layer) {
            if ($wanted->isZero()) {
                break;
            }
            $available = Decimal::of($layer->remaining_quantity);
            $take = $wanted->isLessThan($available) ? $wanted : $available;
            $parts[] = new LayerPart($layer, $take->negated(), $this->share(Decimal::of($layer->remaining_value), $take, $available)->negated());
            $wanted = $wanted->minus($take);
        }

        if (! $wanted->isZero() && $shortCost !== null && $date !== null) {
            $parts[] = $this->newLayer($movement, $wanted->negated(), Decimal::value($wanted->multipliedBy($shortCost))->negated(), $shortCost, $date);
        } elseif (! $wanted->isZero()) {
            throw new BusinessRuleException('STOCK_LAYERS_SHORT', "The stock layers of product #{$movement->productId} are {$wanted} short. Run the inventory reconciliation.", status: 409);
        }

        return $parts;
    }

    /**
     * Arriving stock first covers what was sold before it arrived. The shortfall keeps the cost it
     * was sold at; any difference to the real cost stays on the rest of the arriving stock, or, when
     * nothing is left over, on the emptied layer until the next arrival picks it up. The parts
     * always add up to the movement's value.
     *
     * @param  list<LayerPart>  $arriving  new layers
     * @return list<LayerPart>
     */
    private function fillShortfalls(StockMovementData $movement, array $arriving): array
    {
        $open = StockLayer::query()
            ->where('product_id', $movement->productId)
            ->where('warehouse_id', $movement->warehouseId)
            ->where(fn ($query) => $query->where('remaining_quantity', '<', 0)
                ->orWhere(fn ($inner) => $inner->where('remaining_quantity', 0)->where('remaining_value', '<>', 0)))
            ->orderBy('layer_date')->orderBy('id')
            ->lockForUpdate()
            ->get();
        if ($open->isEmpty()) {
            return $arriving;
        }

        $owed = [];
        foreach ($open as $layer) {
            $owed[$layer->id] = [Decimal::of($layer->remaining_quantity)->negated(), Decimal::of($layer->remaining_value)->negated()];
        }

        $parts = [];
        foreach ($arriving as $part) {
            $left = $part->quantity;
            $value = $part->value;
            foreach ($open as $layer) {
                [$quantityOwed, $valueOwed] = $owed[$layer->id];
                if ($left->isZero() || ! $quantityOwed->isPositive()) {
                    continue;
                }
                $take = $left->isLessThan($quantityOwed) ? $left : $quantityOwed;
                $filled = $this->share($valueOwed, $take, $quantityOwed);
                $left = $left->minus($take);
                // The last of the arriving stock takes all its remaining value with it.
                if ($left->isZero()) {
                    $filled = $value;
                }
                $value = $value->minus($filled);
                $owed[$layer->id] = [$quantityOwed->minus($take), $valueOwed->minus($filled)];
                $parts[] = new LayerPart($layer, $take, $filled);
            }

            if ($left->isZero()) {
                continue;
            }
            foreach ($open as $layer) {
                [$quantityOwed, $valueOwed] = $owed[$layer->id];
                // Value left on an emptied layer moves onto this stock.
                if ($quantityOwed->isZero() && ! $valueOwed->isZero() && ! $value->minus($valueOwed)->isNegative()) {
                    $value = $value->minus($valueOwed);
                    $owed[$layer->id] = [$quantityOwed, BigDecimal::zero()];
                    $parts[] = new LayerPart($layer, BigDecimal::zero(), $valueOwed);
                }
            }
            if ($value->isNegative()) {
                // Sold at a far lower estimate than the real cost: keep this layer at its own cost.
                $own = Decimal::value($left->multipliedBy($part->layer->unit_cost));
                $parts[] = new LayerPart($open->first(), BigDecimal::zero(), $value->minus($own));
                $value = $own;
            }
            $parts[] = new LayerPart($part->layer, $left, $value, $part->prices);
        }

        return $parts;
    }

    /**
     * The exact opposite of what the original movement did to each layer.
     *
     * @return list<LayerPart>
     */
    private function reversal(StockMovementData $movement, BigDecimal $quantity): array
    {
        $original = StockMovement::query()->findOrFail($movement->sourceLineId);
        $entries = $this->entries((int) $original->id);

        if ($entries->isEmpty()) {
            // Posted before layers existed.
            $value = Decimal::value(Decimal::of($original->total_cost)->negated());
            if ($quantity->isPositive()) {
                return [$this->newLayer($movement, $quantity, $value, Decimal::cost($original->unit_cost), $original->movement_date->toDateString())];
            }
            $parts = $this->consume($movement, $quantity->negated());
            if (! $this->sum($parts)->isEqualTo($value)) {
                throw new BusinessRuleException('REVERSAL_COST_MISMATCH', 'This stock was received before FIFO started and can no longer be reversed at its cost. Use a stock adjustment.', status: 409);
            }

            return $parts;
        }

        $layers = StockLayer::query()->whereIn('id', $entries->pluck('stock_layer_id'))->lockForUpdate()->get()->keyBy('id');

        return array_values($entries->map(function (StockLayerEntry $entry) use ($layers): LayerPart {
            $layer = $layers[$entry->stock_layer_id];
            $back = Decimal::of($entry->quantity)->negated();
            if ($back->isNegative() && Decimal::of($layer->remaining_quantity)->plus($back)->isNegative()) {
                throw new BusinessRuleException('STOCK_ALREADY_USED', 'Some of this stock has since been sold or moved, so it cannot be reversed.', status: 409);
            }

            return new LayerPart($layer, $back, Decimal::of($entry->value)->negated());
        })->all());
    }

    /**
     * The destination receives the same layers the source gave up, keeping their age, cost and prices.
     *
     * @return list<LayerPart>
     */
    private function transferred(StockMovementData $movement, StockMovement $from): array
    {
        $entries = $this->entries((int) $from->id);
        $layers = StockLayer::query()->whereIn('id', $entries->pluck('stock_layer_id'))->get()->keyBy('id');
        $prices = DB::table('stock_layer_prices')->whereIn('stock_layer_id', $entries->pluck('stock_layer_id'))->orderBy('id')->get()->groupBy('stock_layer_id');

        return array_values($entries->map(function (StockLayerEntry $entry) use ($movement, $layers, $prices): LayerPart {
            $source = $layers[$entry->stock_layer_id];

            return $this->newLayer(
                $movement,
                Decimal::of($entry->quantity)->negated(),
                Decimal::of($entry->value)->negated(),
                Decimal::cost($source->unit_cost),
                $source->layer_date->toDateString(),
                $source->batch_reference,
                array_values($prices->get($source->id, collect())->map(fn ($price): array => [
                    'price_list_id' => (int) $price->price_list_id, 'unit_id' => (int) $price->unit_id, 'price' => (string) $price->price,
                ])->all()),
                $source->batch_id,
            );
        })->all());
    }

    /**
     * Returned goods go back into the layers the sale took them from, last taken first. Empty when
     * the sale has no layers.
     *
     * @return list<LayerPart>
     */
    private function returned(int $saleMovementId, BigDecimal $wanted): array
    {
        $entries = $this->entries($saleMovementId)->reverse();
        if ($entries->isEmpty()) {
            return [];
        }
        $layers = StockLayer::query()->whereIn('id', $entries->pluck('stock_layer_id'))->lockForUpdate()->get()->keyBy('id');

        $parts = [];
        foreach ($entries as $entry) {
            $open = Decimal::of($entry->quantity)->negated()->minus($entry->returned_quantity);
            if ($wanted->isZero() || ! $open->isPositive()) {
                continue;
            }
            $take = $wanted->isLessThan($open) ? $wanted : $open;
            $openValue = Decimal::of($entry->value)->negated()->minus($entry->returned_value);
            $parts[] = new LayerPart($layers[$entry->stock_layer_id], $take, $this->share($openValue, $take, $open), returnOf: $entry);
            $wanted = $wanted->minus($take);
        }

        if (! $wanted->isZero()) {
            throw new BusinessRuleException('RETURN_EXCEEDS_ISSUE', 'More is being returned than the sale took out of stock.');
        }

        return $parts;
    }

    /** The part of $value that belongs to $take out of $whole; all of it when taking the whole. */
    private function share(BigDecimal $value, BigDecimal $take, BigDecimal $whole): BigDecimal
    {
        return $take->isEqualTo($whole) ? $value : Decimal::value(Decimal::divide($value->multipliedBy($take), $whole, 6));
    }

    /**
     * @return Collection<int, StockLayerEntry>
     */
    private function entries(int $movementId): Collection
    {
        return StockLayerEntry::query()->where('stock_movement_id', $movementId)->orderBy('id')->get();
    }

    /**
     * @param  list<LayerPart>  $parts
     */
    private function sum(array $parts): BigDecimal
    {
        return array_reduce($parts, fn (BigDecimal $total, LayerPart $part): BigDecimal => $total->plus($part->value), BigDecimal::zero());
    }

    /**
     * @param  list<array{price_list_id: int, unit_id: int, price: string}>  $prices
     */
    private function newLayer(StockMovementData $movement, BigDecimal $quantity, BigDecimal $value, BigDecimal $cost, string $date, ?string $batchReference = null, array $prices = [], ?int $batchId = null): LayerPart
    {
        $layer = new StockLayer([
            'product_id' => $movement->productId,
            'warehouse_id' => $movement->warehouseId,
            'batch_id' => $batchId ?? $movement->batchId,
            'batch_reference' => $batchReference,
            'layer_date' => $date,
            'unit_cost' => (string) $cost,
        ]);

        return new LayerPart($layer, $quantity, $value, $prices);
    }
}

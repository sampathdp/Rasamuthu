<?php

namespace App\Modules\Sales\Services;

use App\Modules\Core\Support\Decimal;
use App\Modules\Inventory\Models\StockLayer;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sale prices that travel with the stock: the oldest batch is sold first, at its own price. A
 * quantity that runs into a batch with another price is split.
 */
class BatchPricingService
{
    public function __construct(private readonly UnitConversionService $units) {}

    /**
     * Splits a quantity (in the invoice unit) over the warehouse's layers, oldest first. A layer
     * without a price for the list takes the list price.
     *
     * @param  BigDecimal  $skip  base quantity already taken by earlier lines of the same document; advanced here
     * @return list<array{quantity: BigDecimal, price: string|null, source: string}>
     */
    public function tranches(Product $product, int $warehouseId, int $unitId, string $factor, BigDecimal $quantity, ?int $priceListId, ?string $listPrice, ?int $batchId, BigDecimal &$skip): array
    {
        $fallback = ['price' => $listPrice !== null ? (string) Decimal::of($listPrice)->toScale(4) : null, 'source' => 'list'];
        $layers = StockLayer::query()
            ->where('product_id', $product->id)->where('warehouse_id', $warehouseId)
            ->when($batchId !== null, fn ($query) => $query->where('batch_id', $batchId))
            ->where('remaining_quantity', '>', 0)
            ->orderBy('layer_date')->orderBy('id')
            ->get();
        $prices = $this->layerPrices($layers, $priceListId);
        // Whole quantities stay whole: a unit that straddles two layers takes the older price.
        $scale = $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down)) ? 0 : 4;

        $tranches = [];
        $wanted = $quantity;
        $passed = BigDecimal::zero();
        foreach ($layers as $layer) {
            if ($wanted->isZero()) {
                break;
            }
            $end = $passed->plus($layer->remaining_quantity);
            $from = $passed->plus($layer->remaining_quantity)->minus($skip);
            $passed = $end;
            if (! $from->isPositive()) {
                continue;
            }
            $available = $from->isGreaterThan($layer->remaining_quantity) ? Decimal::of($layer->remaining_quantity) : $from;
            $units = $available->dividedBy($factor, $scale, RoundingMode::Up);
            $take = $units->isLessThan($wanted) ? $units : $wanted;

            $price = $this->priceFor($product, $prices->get($layer->id), $unitId, $factor);
            $this->add($tranches, $take, $price !== null ? ['price' => $price, 'source' => 'batch'] : $fallback);
            $skip = $skip->plus($take->multipliedBy($factor));
            $wanted = $wanted->minus($take);
        }

        // More than the stock held: posting refuses it, but a draft still needs a price.
        if (! $wanted->isZero()) {
            $this->add($tranches, $wanted, $fallback);
            $skip = $skip->plus($wanted->multipliedBy($factor));
        }

        return $tranches;
    }

    /**
     * Whether a price is one the phone could have printed: a batch of this product that was in
     * the warehouse, or any price list record.
     */
    public function isKnownPrice(Product $product, int $warehouseId, int $unitId, string $factor, string $price): bool
    {
        $wanted = Decimal::of($price);
        if (DB::table('product_prices')->where('product_id', $product->id)->where('unit_id', $unitId)->where('price', (string) $wanted->toScale(4, RoundingMode::HalfUp))->exists()) {
            return true;
        }

        return DB::table('stock_layer_prices as p')
            ->join('stock_layers as l', 'l.id', '=', 'p.stock_layer_id')
            ->where('l.product_id', $product->id)->where('l.warehouse_id', $warehouseId)
            ->select(['p.unit_id', 'p.price'])->distinct()->get()
            ->contains(fn (object $row): bool => $this->convert($product, (string) $row->price, (int) $row->unit_id, $unitId, $factor)->isEqualTo($wanted));
    }

    /**
     * @param  list<array{quantity: BigDecimal, price: string|null, source: string}>  $tranches
     * @param  array{price: string|null, source: string}  $price
     */
    private function add(array &$tranches, BigDecimal $quantity, array $price): void
    {
        $last = array_key_last($tranches);
        if ($last !== null && $tranches[$last]['price'] === $price['price'] && $tranches[$last]['source'] === $price['source']) {
            $tranches[$last]['quantity'] = $tranches[$last]['quantity']->plus($quantity);

            return;
        }
        $tranches[] = ['quantity' => $quantity] + $price;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, StockLayer>  $layers
     * @return Collection<int|string, Collection<int, object>>
     */
    private function layerPrices($layers, ?int $priceListId): Collection
    {
        return DB::table('stock_layer_prices')
            ->whereIn('stock_layer_id', $layers->pluck('id'))
            ->where('price_list_id', $priceListId)
            ->orderBy('id')->get()->groupBy('stock_layer_id');
    }

    /**
     * The layer's price in the invoice unit: recorded for that unit, else converted.
     *
     * @param  Collection<int, object>|null  $prices
     */
    private function priceFor(Product $product, ?Collection $prices, int $unitId, string $factor): ?string
    {
        $record = $prices?->firstWhere('unit_id', $unitId) ?? $prices?->first();

        return $record === null ? null : (string) $this->convert($product, (string) $record->price, (int) $record->unit_id, $unitId, $factor);
    }

    private function convert(Product $product, string $price, int $fromUnitId, int $toUnitId, string $toFactor): BigDecimal
    {
        if ($fromUnitId === $toUnitId) {
            return Decimal::of($price)->toScale(4, RoundingMode::HalfUp);
        }

        return Decimal::of($price)->multipliedBy($toFactor)->dividedBy($this->units->factorToBase($product, $fromUnitId), 4, RoundingMode::HalfUp);
    }
}

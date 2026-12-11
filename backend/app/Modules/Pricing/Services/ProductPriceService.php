<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductPrice;
use App\Modules\Products\Services\UnitConversionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for product prices (effective-dated price history).
 *
 * Rules:
 * - Active records of the same list, product and unit never overlap (PRICE_PERIOD_OVERLAP).
 *   "supersede" ends an earlier price the day before the new one starts instead.
 * - Writes lock the product row, so concurrent writes for one product are serialised and the
 *   overlap check cannot be raced.
 * - A price "has been used" when a non-cancelled sales invoice dated inside its window sold
 *   that product in that unit on that list. Its amount, minimum price and start date are then
 *   locked: a new version must be created instead. Its end date can only move to a date on or
 *   after the last use. Invoices store their own unit prices, so nothing here ever changes a
 *   posted invoice; the locks keep historical price lookups consistent with what was charged.
 * - Records are never deleted; they are deactivated.
 */
class ProductPriceService
{
    private const OPEN_END = '9999-12-31';

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly UnitConversionService $conversions,
    ) {}

    /**
     * @param  array{price_list_id: int, product_id: int, unit_id: int, price: string, minimum_price?: string|null, effective_from: string, effective_to?: string|null, notes?: string|null, supersede?: bool}  $data
     */
    public function create(array $data): ProductPrice
    {
        return DB::transaction(function () use ($data): ProductPrice {
            /** @var Product $product */
            $product = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
            /** @var PriceList $priceList */
            $priceList = PriceList::query()->findOrFail($data['price_list_id']);
            if (! $priceList->is_active) {
                throw new BusinessRuleException('PRICE_LIST_INACTIVE', "Price list {$priceList->code} is inactive.");
            }
            $this->conversions->factorToBase($product, (int) $data['unit_id']);

            $price = new ProductPrice([
                'price_list_id' => $priceList->id,
                'product_id' => $product->id,
                'unit_id' => (int) $data['unit_id'],
                'price' => (string) Decimal::of($data['price'])->toScale(4),
                'minimum_price' => (string) Decimal::of($data['minimum_price'] ?? '0')->toScale(4),
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_active' => true,
            ]);
            $this->assertAmounts($price);

            $overlapping = $this->overlapping($price);
            if ($overlapping !== []) {
                if (! ($data['supersede'] ?? false)) {
                    $this->throwOverlap($overlapping);
                }
                $this->supersede($price, $overlapping);
            }

            $price->save();
            $this->auditLogger->record('product_price_created', 'pricing', $price, newValues: $this->snapshot($price));

            return $price;
        });
    }

    /**
     * @param  array<string, mixed>  $data  price, minimum_price, effective_from, effective_to, notes
     */
    public function update(ProductPrice $price, array $data): ProductPrice
    {
        return DB::transaction(function () use ($price, $data): ProductPrice {
            Product::query()->lockForUpdate()->findOrFail($price->product_id);
            /** @var ProductPrice $price */
            $price = ProductPrice::query()->lockForUpdate()->findOrFail($price->id);
            $originalEnd = $price->effective_to?->toDateString();

            foreach (['price', 'minimum_price'] as $field) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = (string) Decimal::of($data[$field] ?? '0')->toScale(4);
                }
            }
            $price->fill(array_intersect_key($data, array_flip(['price', 'minimum_price', 'effective_from', 'effective_to', 'notes'])));
            if (! $price->isDirty()) {
                return $price;
            }
            $this->assertAmounts($price);

            $lockedFields = array_values(array_filter(['price', 'minimum_price', 'effective_from'], fn (string $field): bool => $price->isDirty($field)));
            if ($lockedFields !== [] && ($lastUse = $this->lastUse($price, $price->getOriginal('effective_from'), $originalEnd)) !== null) {
                throw new BusinessRuleException('PRICE_IN_USE', 'This price was charged on invoices dated '.$lastUse.' or earlier. Create a new price version instead of changing it.', [
                    'fields' => $lockedFields, 'last_used_on' => $lastUse,
                ], 409);
            }

            if ($price->isDirty('effective_to') && $price->effective_to !== null) {
                $lastUse = $this->lastUse($price, $price->effective_from->toDateString(), $originalEnd);
                if ($lastUse !== null && $lastUse > $price->effective_to->toDateString()) {
                    throw new BusinessRuleException('PRICE_IN_USE', "This price was charged on invoices dated up to {$lastUse}; it cannot end earlier.", ['last_used_on' => $lastUse], 409);
                }
            }

            if ($price->is_active && ($overlapping = $this->overlapping($price)) !== []) {
                $this->throwOverlap($overlapping);
            }

            $this->auditLogger->recordModelChanges('product_price_updated', 'pricing', $price);
            $price->save();

            return $price;
        });
    }

    public function setActive(ProductPrice $price, bool $active): ProductPrice
    {
        return DB::transaction(function () use ($price, $active): ProductPrice {
            Product::query()->lockForUpdate()->findOrFail($price->product_id);
            /** @var ProductPrice $price */
            $price = ProductPrice::query()->lockForUpdate()->findOrFail($price->id);
            if ($price->is_active === $active) {
                return $price;
            }

            if ($active) {
                if (($overlapping = $this->overlapping($price)) !== []) {
                    $this->throwOverlap($overlapping);
                }
                if (! PriceList::query()->whereKey($price->price_list_id)->value('is_active')) {
                    throw new BusinessRuleException('PRICE_LIST_INACTIVE', 'The price list of this price is inactive.');
                }
            }

            $price->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'product_price_activated' : 'product_price_deactivated', 'pricing', $price);
            $price->save();

            return $price;
        });
    }

    /**
     * Date of the latest non-cancelled invoice, inside the given window, that sold the product
     * in the price's unit on the price's list. Invoices that relied on the default list record
     * no price list, so for the default list those invoices count too.
     */
    public function lastUse(ProductPrice $price, mixed $from, ?string $to): ?string
    {
        $from = $from instanceof \DateTimeInterface ? $from->format('Y-m-d') : (string) $from;
        $isDefault = (bool) PriceList::query()->whereKey($price->price_list_id)->value('is_default');

        $date = DB::table('sales_invoice_items as it')
            ->join('sales_invoices as i', 'i.id', '=', 'it.sales_invoice_id')
            ->where('it.product_id', $price->product_id)
            ->where('it.unit_id', $price->unit_id)
            ->where('it.is_free_issue', false)
            ->where('i.status', '<>', 'cancelled')
            ->where(fn ($query) => $isDefault
                ? $query->where('i.price_list_id', $price->price_list_id)->orWhereNull('i.price_list_id')
                : $query->where('i.price_list_id', $price->price_list_id))
            ->where('i.invoice_date', '>=', $from)
            ->where('i.invoice_date', '<=', $to ?? self::OPEN_END)
            ->max('i.invoice_date');

        return $date !== null ? CarbonImmutable::parse((string) $date)->toDateString() : null;
    }

    /**
     * Active records of the same list, product and unit whose window overlaps $price's window.
     *
     * @return list<ProductPrice>
     */
    public function overlapping(ProductPrice $price): array
    {
        $from = $this->dateString($price->effective_from);
        $to = $price->effective_to !== null ? $this->dateString($price->effective_to) : self::OPEN_END;

        return array_values(ProductPrice::query()
            ->where('price_list_id', $price->price_list_id)
            ->where('product_id', $price->product_id)
            ->where('unit_id', $price->unit_id)
            ->where('is_active', true)
            ->when($price->exists, fn ($query) => $query->whereKeyNot($price->id))
            ->where('effective_from', '<=', $to)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->orderBy('effective_from')
            ->get()
            ->all());
    }

    /**
     * Ends the single earlier price the day before the new price starts. Only an earlier price
     * whose remaining period is fully covered by the new price can be superseded, so no date
     * that had a price loses it.
     *
     * @param  list<ProductPrice>  $overlapping
     */
    private function supersede(ProductPrice $new, array $overlapping): void
    {
        $newFrom = $this->dateString($new->effective_from);
        $newTo = $new->effective_to !== null ? $this->dateString($new->effective_to) : null;
        $previous = $overlapping[0];
        $previousTo = $previous->effective_to?->toDateString();

        $supersedable = count($overlapping) === 1
            && $previous->effective_from->toDateString() < $newFrom
            && ($newTo === null || ($previousTo !== null && $previousTo <= $newTo));
        if (! $supersedable) {
            $this->throwOverlap($overlapping);
        }

        $lastUse = $this->lastUse($previous, $newFrom, $previousTo);
        if ($lastUse !== null) {
            throw new BusinessRuleException('PRICE_IN_USE', "The current price was charged on invoices dated {$lastUse}, on or after the new start date. Choose a later start date.", ['last_used_on' => $lastUse], 409);
        }

        $previous->effective_to = Carbon::parse($newFrom)->subDay();
        $this->auditLogger->recordModelChanges('product_price_superseded', 'pricing', $previous, "Superseded by a price from {$newFrom}");
        $previous->save();
    }

    private function assertAmounts(ProductPrice $price): void
    {
        if (Decimal::of($price->minimum_price)->isGreaterThan($price->price)) {
            throw new BusinessRuleException('MINIMUM_PRICE_ABOVE_PRICE', 'The minimum price cannot exceed the price.');
        }
        if ($price->effective_to !== null && $this->dateString($price->effective_to) < $this->dateString($price->effective_from)) {
            throw new BusinessRuleException('INVALID_EFFECTIVE_DATES', 'The end date cannot be before the start date.');
        }
    }

    /**
     * @param  list<ProductPrice>  $overlapping
     */
    private function throwOverlap(array $overlapping): never
    {
        throw new BusinessRuleException('PRICE_PERIOD_OVERLAP', 'Another active price for this product and unit on this price list covers part of the same period.', [
            'conflicting_prices' => array_map(fn (ProductPrice $price): array => [
                'id' => $price->ulid,
                'effective_from' => $price->effective_from->toDateString(),
                'effective_to' => $price->effective_to?->toDateString(),
            ], $overlapping),
        ], 409);
    }

    private function dateString(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : CarbonImmutable::parse((string) $value)->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ProductPrice $price): array
    {
        return [
            'price_list_id' => $price->price_list_id,
            'product_id' => $price->product_id,
            'unit_id' => $price->unit_id,
            'price' => (string) $price->price,
            'minimum_price' => (string) $price->minimum_price,
            'effective_from' => $this->dateString($price->effective_from),
            'effective_to' => $price->effective_to !== null ? $this->dateString($price->effective_to) : null,
        ];
    }
}

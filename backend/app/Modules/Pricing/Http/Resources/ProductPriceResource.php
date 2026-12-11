<?php

namespace App\Modules\Pricing\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Products\Models\ProductPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A price record. "currency_code" and "prices_include_tax" come from the price list.
 * "period_status" is relative to today's business date: scheduled, current or expired.
 *
 * @mixin ProductPrice
 */
class ProductPriceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $today = BusinessClock::todayString();
        $from = $this->effective_from->toDateString();
        $to = $this->effective_to?->toDateString();

        return [
            'id' => $this->ulid,
            'price_list' => PublicReference::of($this->priceList),
            'product' => PublicReference::of($this->product),
            'unit' => PublicReference::of($this->unit),
            'currency_code' => $this->priceList->currency_code,
            'prices_include_tax' => $this->priceList->prices_include_tax,
            'price' => (string) $this->price,
            'minimum_price' => (string) $this->minimum_price,
            'effective_from' => $from,
            'effective_to' => $to,
            'is_active' => $this->is_active,
            'status' => $this->is_active ? 'active' : 'inactive',
            'period_status' => $from > $today ? 'scheduled' : ($to !== null && $to < $today ? 'expired' : 'current'),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

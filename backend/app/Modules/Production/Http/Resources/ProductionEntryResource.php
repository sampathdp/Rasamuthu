<?php

namespace App\Modules\Production\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Production\Models\ProductionEntry;
use App\Modules\Production\Models\ProductionEntryItem;
use App\Modules\Production\Models\ProductionEntryItemPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductionEntry
 */
class ProductionEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'entry_number' => $this->entry_number,
            'production_date' => $this->production_date->toDateString(),
            'status' => $this->status->value,
            'warehouse' => $this->whenLoaded('warehouse', fn () => PublicReference::of($this->warehouse)),
            'batch_reference' => $this->batch_reference,
            'total_cost' => (string) $this->total_cost,
            'notes' => $this->notes,
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'line_count' => $this->whenCounted('items'),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (ProductionEntryItem $item): array => [
                'line_number' => $item->line_number,
                'product' => PublicReference::of($item->product),
                'unit' => PublicReference::of($item->unit),
                'quantity' => (string) $item->quantity,
                'base_quantity' => (string) $item->base_quantity,
                'unit_cost' => (string) $item->unit_cost,
                'total_cost' => (string) $item->total_cost,
                'prices' => $item->prices->map(fn (ProductionEntryItemPrice $price): array => [
                    'price_list' => PublicReference::of($price->priceList),
                    'price' => (string) $price->price,
                ])->values(),
            ])->values()),
        ];
    }
}

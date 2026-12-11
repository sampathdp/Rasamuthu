<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\GoodsReceivedNoteItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin GoodsReceivedNote
 */
class GoodsReceivedNoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'grn_number' => $this->grn_number,
            'received_date' => $this->received_date->toDateString(),
            'status' => $this->status->value,
            'supplier' => $this->whenLoaded('supplier', fn () => PublicReference::of($this->supplier)),
            'warehouse' => $this->whenLoaded('warehouse', fn () => PublicReference::of($this->warehouse)),
            'supplier_delivery_reference' => $this->supplier_delivery_reference,
            'total_cost' => (string) $this->total_cost,
            'notes' => $this->notes,
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'line_count' => $this->whenCounted('items'),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (GoodsReceivedNoteItem $item): array => [
                'line_number' => $item->line_number,
                'product' => PublicReference::of($item->product),
                'unit' => PublicReference::of($item->unit),
                'quantity' => (string) $item->quantity,
                'base_quantity' => (string) $item->base_quantity,
                'unit_cost' => (string) $item->unit_cost,
                'total_cost' => (string) $item->total_cost,
            ])->values()),
        ];
    }
}

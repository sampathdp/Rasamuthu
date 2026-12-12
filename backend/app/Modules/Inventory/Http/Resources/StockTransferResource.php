<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Core\Support\CostVisibility;
use App\Modules\Inventory\Models\StockTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockTransfer
 */
class StockTransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $warehouse = fn ($w): array => ['id' => $w->ulid, 'code' => $w->code, 'name' => $w->name];

        $showCosts = CostVisibility::allows($request);

        return [
            'id' => $this->ulid,
            'transfer_number' => $this->transfer_number,
            'transfer_type' => $this->transfer_type,
            'transfer_date' => $this->transfer_date->toDateString(),
            'status' => $this->status->value,
            'source_warehouse' => $this->whenLoaded('sourceWarehouse', fn (): array => $warehouse($this->sourceWarehouse)),
            'destination_warehouse' => $this->whenLoaded('destinationWarehouse', fn (): array => $warehouse($this->destinationWarehouse)),
            'notes' => $this->notes,
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'line_number' => $item->line_number,
                'product' => ['id' => $item->product->ulid, 'code' => $item->product->code, 'name' => $item->product->name],
                'quantity' => (string) $item->quantity,
                'base_quantity' => (string) $item->base_quantity,
                ...($showCosts ? ['unit_cost' => (string) $item->unit_cost, 'total_cost' => (string) $item->total_cost] : []),
            ])),
        ];
    }
}

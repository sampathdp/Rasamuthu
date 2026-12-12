<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Core\Support\CostVisibility;
use App\Modules\Inventory\Models\StockAdjustment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockAdjustment
 */
class StockAdjustmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $showCosts = CostVisibility::allows($request);

        return [
            'id' => $this->ulid,
            'adjustment_number' => $this->adjustment_number,
            'adjustment_date' => $this->adjustment_date->toDateString(),
            'status' => $this->status->value,
            'warehouse' => $this->whenLoaded('warehouse', fn (): array => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'reason' => $this->whenLoaded('reason', fn (): array => ['code' => $this->reason->code, 'name' => $this->reason->name]),
            'total_value' => $this->when($showCosts, fn (): string => (string) $this->total_value),
            'notes' => $this->notes,
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'line_number' => $item->line_number,
                'product' => ['id' => $item->product->ulid, 'code' => $item->product->code, 'name' => $item->product->name],
                'direction' => $item->direction,
                'quantity' => (string) $item->quantity,
                'base_quantity' => (string) $item->base_quantity,
                ...($showCosts ? ['unit_cost' => (string) $item->unit_cost, 'total_cost' => (string) $item->total_cost] : []),
            ])),
        ];
    }
}

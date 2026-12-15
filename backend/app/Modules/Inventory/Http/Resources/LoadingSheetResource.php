<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Core\Support\CostVisibility;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Services\LoadingSheetService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockTransfer
 */
class LoadingSheetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $showCosts = CostVisibility::allows($request);
        $type = array_search($this->transfer_type, array_map(fn (array $t): string => $t['transfer_type'], LoadingSheetService::TYPES), true);
        $warehouse = fn ($w): array => ['id' => $w->ulid, 'code' => $w->code, 'name' => $w->name, 'type' => $w->warehouse_type->value];

        return [
            'id' => $this->ulid,
            'sheet_number' => $this->loading_sheet_number,
            'transfer_number' => $this->transfer_number,
            'type' => $type === false ? null : $type,
            'transfer_date' => $this->transfer_date->toDateString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'status' => $this->status->value,
            'confirmation_status' => $this->confirmation_status,
            'notes' => $this->notes,
            'reason' => $this->reason,
            'source_warehouse' => $this->whenLoaded('sourceWarehouse', fn (): array => $warehouse($this->sourceWarehouse)),
            'destination_warehouse' => $this->whenLoaded('destinationWarehouse', fn (): array => $warehouse($this->destinationWarehouse)),
            'vehicle' => $this->whenLoaded('vehicle', fn (): ?array => $this->vehicle === null ? null : [
                'id' => $this->vehicle->ulid, 'code' => $this->vehicle->code, 'registration_number' => $this->vehicle->registration_number,
            ]),
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn (): ?array => $this->salesRepresentative === null ? null : [
                'id' => $this->salesRepresentative->ulid, 'code' => $this->salesRepresentative->code, 'name' => $this->salesRepresentative->name,
            ]),
            'issued_by' => $this->whenLoaded('postedByUser', fn (): ?array => $this->postedByUser === null ? null : ['id' => $this->postedByUser->ulid, 'name' => $this->postedByUser->name]),
            'issued_at' => $this->posted_at?->toIso8601ZuluString(),
            'received_by' => $this->whenLoaded('receivedByUser', fn (): ?array => $this->receivedByUser === null ? null : ['id' => $this->receivedByUser->ulid, 'name' => $this->receivedByUser->name]),
            'confirmed_at' => $this->confirmed_at?->toIso8601ZuluString(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'line_number' => $item->line_number,
                'product' => ['id' => $item->product->ulid, 'code' => $item->product->code, 'name' => $item->product->name],
                'unit' => $item->relationLoaded('unit') && $item->unit !== null ? $item->unit->code : null,
                'quantity' => (string) $item->quantity,
                'base_quantity' => (string) $item->base_quantity,
                ...($showCosts ? ['unit_cost' => (string) $item->unit_cost, 'total_cost' => (string) $item->total_cost] : []),
            ])),
        ];
    }
}

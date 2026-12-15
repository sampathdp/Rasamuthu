<?php

namespace App\Modules\Warehouses\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Warehouse
 */
class WarehouseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'name' => $this->name,
            'warehouse_type' => $this->warehouse_type->value,
            'branch' => $this->whenLoaded('branch', fn () => PublicReference::of($this->branch)),
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative === null ? null : [
                'id' => $this->salesRepresentative->ulid,
                'code' => $this->salesRepresentative->code,
                'name' => $this->salesRepresentative->name,
            ]),
            'inventory_account' => $this->whenLoaded('inventoryAccount', fn () => PublicReference::of($this->inventoryAccount)),
            'allow_negative_stock' => $this->allow_negative_stock,
            'is_sellable_stock' => $this->is_sellable_stock,
            'address' => $this->address,
            'is_active' => $this->is_active,
            'locations' => $this->whenLoaded('locations', fn () => $this->locations->map(fn (WarehouseLocation $location): array => [
                'code' => $location->code,
                'name' => $location->name,
                'is_default' => $location->is_default,
                'is_active' => $location->is_active,
            ])->values()),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

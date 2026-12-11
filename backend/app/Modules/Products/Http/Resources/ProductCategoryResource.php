<?php

namespace App\Modules\Products\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Products\Models\ProductCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductCategory
 */
class ProductCategoryResource extends JsonResource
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
            'description' => $this->description,
            'parent' => $this->whenLoaded('parent', fn () => PublicReference::of($this->parent)),
            'revenue_account' => $this->whenLoaded('revenueAccount', fn () => PublicReference::of($this->revenueAccount)),
            'cogs_account' => $this->whenLoaded('cogsAccount', fn () => PublicReference::of($this->cogsAccount)),
            'inventory_account' => $this->whenLoaded('inventoryAccount', fn () => PublicReference::of($this->inventoryAccount)),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

<?php

namespace App\Modules\Products\Http\Resources;

use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UnitOfMeasure
 */
class UnitOfMeasureResource extends JsonResource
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
            'uom_category' => $this->uom_category,
            'ratio_to_category_base' => (string) $this->ratio_to_category_base,
            'is_category_base' => $this->is_category_base,
            'decimal_places' => (int) $this->decimal_places,
            'is_active' => $this->is_active,
        ];
    }
}

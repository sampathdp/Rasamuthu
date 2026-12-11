<?php

namespace App\Modules\Pricing\Http\Resources;

use App\Modules\Products\Models\PriceList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PriceList
 */
class PriceListResource extends JsonResource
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
            'currency_code' => $this->currency_code,
            'prices_include_tax' => $this->prices_include_tax,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'prices_count' => $this->whenCounted('prices'),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

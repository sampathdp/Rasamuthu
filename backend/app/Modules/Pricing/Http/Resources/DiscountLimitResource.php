<?php

namespace App\Modules\Pricing\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Pricing\Models\DiscountLimit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DiscountLimit
 */
class DiscountLimitResource extends JsonResource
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
            'product' => PublicReference::of($this->product),
            'customer' => PublicReference::of($this->customer),
            'customer_category' => PublicReference::of($this->customerCategory),
            'max_discount_percent' => $this->max_discount_percent !== null ? (string) $this->max_discount_percent : null,
            'max_discount_amount' => $this->max_discount_amount !== null ? (string) $this->max_discount_amount : null,
            'effective_from' => $this->effective_from->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'is_active' => $this->is_active,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Branch
 */
class BranchResource extends JsonResource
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
            'legal_name' => $this->legal_name,
            'business_registration_number' => $this->business_registration_number,
            'taxpayer_identification_number' => $this->taxpayer_identification_number,
            'vat_registration_number' => $this->vat_registration_number,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'district' => $this->district,
            'phone' => $this->phone,
            'is_head_office' => $this->is_head_office,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

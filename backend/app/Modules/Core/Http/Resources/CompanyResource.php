<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Company
 */
class CompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'legal_name' => $this->legal_name,
            'trading_name' => $this->trading_name,
            'business_registration_number' => $this->business_registration_number,
            'taxpayer_identification_number' => $this->taxpayer_identification_number,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'district' => $this->district,
            'province' => $this->province,
            'postal_code' => $this->postal_code,
            'country_code' => $this->country_code,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'base_currency_code' => $this->base_currency_code,
            'timezone' => $this->timezone,
            'financial_year_start_month' => $this->financial_year_start_month,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

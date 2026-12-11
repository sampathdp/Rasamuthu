<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAddress;
use App\Modules\Suppliers\Models\SupplierContact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Supplier
 */
class SupplierResource extends JsonResource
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
            'business_name' => $this->business_name,
            'status' => $this->status,
            'payment_term' => $this->whenLoaded('paymentTerm', fn () => PublicReference::of($this->paymentTerm)),
            'tax_category' => $this->whenLoaded('taxCategory', fn () => PublicReference::of($this->taxCategory)),
            'business_registration_number' => $this->business_registration_number,
            'vat_registration_number' => $this->vat_registration_number,
            'credit_days' => $this->credit_days,
            'phone' => $this->phone,
            'email' => $this->email,
            'bank_name' => $this->bank_name,
            'bank_account_name' => $this->bank_account_name,
            'bank_account_number' => $this->bank_account_number,
            'notes' => $this->notes,
            'contacts' => $this->whenLoaded('contacts', fn () => $this->contacts->map(fn (SupplierContact $contact): array => $contact->only([
                'name', 'designation', 'phone', 'mobile', 'email', 'is_primary',
            ]))->values()),
            'addresses' => $this->whenLoaded('addresses', fn () => $this->addresses->map(fn (SupplierAddress $address): array => $address->only([
                'address_type', 'line1', 'line2', 'city', 'district', 'province', 'postal_code', 'is_default',
            ]))->values()),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

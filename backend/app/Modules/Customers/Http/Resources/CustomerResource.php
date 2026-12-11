<?php

namespace App\Modules\Customers\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerContact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Customer
 */
class CustomerResource extends JsonResource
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
            'branch' => $this->whenLoaded('branch', fn () => PublicReference::of($this->branch)),
            'category' => $this->whenLoaded('category', fn () => PublicReference::of($this->category)),
            'sales_route' => $this->whenLoaded('salesRoute', fn () => PublicReference::of($this->salesRoute)),
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn () => PublicReference::of($this->salesRepresentative)),
            'price_list' => $this->whenLoaded('priceList', fn () => PublicReference::of($this->priceList)),
            'tax_category' => $this->whenLoaded('taxCategory', fn () => PublicReference::of($this->taxCategory)),
            'business_registration_number' => $this->business_registration_number,
            'vat_registration_number' => $this->vat_registration_number,
            'nic_number' => $this->nic_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'latitude' => $this->latitude !== null ? (string) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (string) $this->longitude : null,
            'credit' => [
                'is_credit_allowed' => $this->is_credit_allowed,
                'credit_limit' => (string) $this->credit_limit,
                'credit_days' => $this->credit_days,
                'payment_term' => $this->whenLoaded('paymentTerm', fn () => PublicReference::of($this->paymentTerm)),
            ],
            'notes' => $this->notes,
            'contacts' => $this->whenLoaded('contacts', fn () => $this->contacts->map(fn (CustomerContact $contact): array => $contact->only([
                'name', 'designation', 'phone', 'mobile', 'email', 'is_primary',
            ]))->values()),
            'addresses' => $this->whenLoaded('addresses', fn () => $this->addresses->map(fn (CustomerAddress $address): array => $address->only([
                'address_type', 'line1', 'line2', 'city', 'district', 'province', 'postal_code', 'is_default',
            ]))->values()),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}

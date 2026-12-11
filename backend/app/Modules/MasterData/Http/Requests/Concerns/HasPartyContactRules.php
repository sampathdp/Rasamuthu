<?php

namespace App\Modules\MasterData\Http\Requests\Concerns;

use Illuminate\Validation\Rule;

/**
 * Validation for the contacts and billing/delivery addresses of customers and suppliers.
 * When sent, each list replaces the stored list.
 */
trait HasPartyContactRules
{
    /**
     * @return array<string, mixed>
     */
    protected function partyContactRules(): array
    {
        return [
            'contacts' => ['sometimes', 'array', 'max:20'],
            'contacts.*.name' => ['required', 'string', 'max:150'],
            'contacts.*.designation' => ['nullable', 'string', 'max:100'],
            'contacts.*.phone' => ['nullable', 'string', 'max:30'],
            'contacts.*.mobile' => ['nullable', 'string', 'max:30'],
            'contacts.*.email' => ['nullable', 'email', 'max:150'],
            'contacts.*.is_primary' => ['sometimes', 'boolean'],
            'addresses' => ['sometimes', 'array', 'max:20'],
            'addresses.*.address_type' => ['required', Rule::in(['billing', 'delivery'])],
            'addresses.*.line1' => ['required', 'string', 'max:200'],
            'addresses.*.line2' => ['nullable', 'string', 'max:200'],
            'addresses.*.city' => ['nullable', 'string', 'max:100'],
            'addresses.*.district' => ['nullable', 'string', 'max:100'],
            'addresses.*.province' => ['nullable', 'string', 'max:100'],
            'addresses.*.postal_code' => ['nullable', 'string', 'max:20'],
            'addresses.*.is_default' => ['sometimes', 'boolean'],
        ];
    }
}

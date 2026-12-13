<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCompanyRequest extends FormRequest
{
    /**
     * Shared by create (POST) and update (PATCH): on PATCH every field is optional.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::fieldRules($this->isMethod('PATCH') ? 'sometimes' : 'required');
    }

    /**
     * @return array<string, mixed>
     */
    public static function fieldRules(string $required = 'required'): array
    {
        return [
            'code' => [$required === 'required' ? 'nullable' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'legal_name' => [$required, 'string', 'max:200'],
            'trading_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'business_registration_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'taxpayer_identification_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:200'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:200'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'district' => ['sometimes', 'nullable', 'string', 'max:100'],
            'province' => ['sometimes', 'nullable', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'website' => ['sometimes', 'nullable', 'string', 'max:150'],
            'base_currency_code' => ['sometimes', 'string', 'size:3', 'exists:currencies,code'],
            'financial_year_start_month' => ['sometimes', 'integer', 'between:1,12'],
        ];
    }
}

<?php

namespace App\Modules\Tax\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Pending rates: every field may change. Approved rates: only legal_reference, notes and the
 * end date (the end date needs "tax.rates.approve" and cannot fall before the last document
 * that used the rate).
 */
class UpdateTaxRateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rate' => ['sometimes', 'decimal:0,4', 'min:0', 'max:100'],
            'effective_from' => ['sometimes', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'legal_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'supersede' => ['sometimes', 'boolean'],
        ];
    }
}

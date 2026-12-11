<?php

namespace App\Modules\Pricing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Corrects a price record. The list, product and unit never change (create a new price
 * instead). Once the price has been charged on an invoice, only the end date (not earlier than
 * the last use) and the notes may change.
 */
class UpdateProductPriceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'price' => ['sometimes', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'minimum_price' => ['sometimes', 'nullable', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'effective_from' => ['sometimes', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}

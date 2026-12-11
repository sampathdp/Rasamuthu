<?php

namespace App\Modules\Tax\Http\Requests;

use App\Modules\Tax\Services\TaxCalculator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tax calculation preview. Give tax_category_id, or product_id to use the product's tax
 * category. Nothing is stored.
 */
class TaxCalculationPreviewRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999999999'],
            'amount_includes_tax' => ['sometimes', 'boolean'],
            'tax_category_id' => ['required_without:product_id', 'prohibits:product_id', 'string', 'size:26', Rule::exists('tax_categories', 'ulid')],
            'product_id' => ['required_without:tax_category_id', 'string', 'size:26', Rule::exists('products', 'ulid')->whereNull('deleted_at')],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'direction' => ['sometimes', Rule::in([TaxCalculator::DIRECTION_SALES, TaxCalculator::DIRECTION_PURCHASES])],
        ];
    }
}

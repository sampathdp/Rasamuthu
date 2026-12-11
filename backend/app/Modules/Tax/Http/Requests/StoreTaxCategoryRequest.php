<?php

namespace App\Modules\Tax\Http\Requests;

use App\Modules\Tax\Models\TaxCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "requires_tax_rate": when true, tax calculation for the category fails with
 * TAX_RATE_NOT_CONFIGURED if no approved rate is in effect, instead of producing zero tax.
 */
class StoreTaxCategoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $category = $this->route('taxCategory');
        $categoryId = $category instanceof TaxCategory ? $category->id : null;
        $required = $categoryId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('tax_categories', 'code')->ignore($categoryId)],
            'name' => [$required, 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'requires_tax_rate' => ['sometimes', 'boolean'],
        ];
    }
}

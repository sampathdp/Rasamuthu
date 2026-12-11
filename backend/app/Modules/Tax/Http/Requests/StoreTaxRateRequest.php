<?php

namespace App\Modules\Tax\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Enters a PENDING tax rate (percent, 0-100, up to 4 decimals). It has no effect until another
 * user approves it. "supersede": the new rate may overlap one approved earlier rate, which is
 * end-dated the day before when the new rate is approved.
 */
class StoreTaxRateRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tax_type_id' => ['required', ...$this->publicIdRule('tax_types', 'is_active')],
            'tax_category_id' => ['required', ...$this->publicIdRule('tax_categories', 'is_active')],
            'rate' => ['required', 'decimal:0,4', 'min:0', 'max:100'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'legal_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'supersede' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'tax_type_id' => ['tax_types', 'tax_type_id'],
            'tax_category_id' => ['tax_categories', 'tax_category_id'],
        ]);
    }
}

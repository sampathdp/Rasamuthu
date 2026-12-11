<?php

namespace App\Modules\Products\Http\Requests;

use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "ratio_to_category_base" is how many category base units one of this unit is
 * (e.g. G = 0.001 when KG is the mass base). It is always supplied by the user.
 */
class StoreUnitOfMeasureRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $unit = $this->route('unitOfMeasure');
        $unitId = $unit instanceof UnitOfMeasure ? $unit->id : null;
        $required = $unitId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('units_of_measure', 'code')->ignore($unitId)],
            'name' => [$required, 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'uom_category' => [$required, 'string', 'max:20', 'regex:/^[a-z][a-z0-9_]*$/'],
            'ratio_to_category_base' => [$required, 'decimal:0,8', 'gt:0', 'max:999999999999'],
            'is_category_base' => ['sometimes', 'boolean'],
            'decimal_places' => ['sometimes', 'integer', 'min:0', 'max:4'],
        ];
    }
}

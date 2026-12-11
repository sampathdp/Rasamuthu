<?php

namespace App\Modules\Pricing\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new price version. References are public ULIDs. "supersede" ends the current open-ended
 * price of the same list, product and unit the day before this one starts; without it an
 * overlapping period is rejected with 409 PRICE_PERIOD_OVERLAP.
 */
class StoreProductPriceRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'price_list_id' => ['required', ...$this->publicIdRule('price_lists', 'is_active')],
            'product_id' => ['required', ...$this->publicIdRule('products')],
            'unit_id' => ['required', ...$this->publicIdRule('units_of_measure', 'is_active')],
            'price' => ['required', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'minimum_price' => ['sometimes', 'nullable', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'supersede' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'price_list_id' => ['price_lists', 'price_list_id'],
            'product_id' => ['products', 'product_id'],
            'unit_id' => ['units_of_measure', 'unit_id'],
        ]);
    }
}

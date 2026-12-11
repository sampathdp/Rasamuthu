<?php

namespace App\Modules\Pricing\Http\Requests;

use App\Modules\Products\Models\PriceList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The currency defaults to the base currency and must equal it (multi-currency pricing is not
 * implemented). "prices_include_tax" states whether the list's prices include tax; it is a
 * business convention and has no default assumption beyond the column default (false).
 */
class StorePriceListRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $priceList = $this->route('priceList');
        $priceListId = $priceList instanceof PriceList ? $priceList->id : null;
        $required = $priceListId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('price_lists', 'code')->ignore($priceListId)],
            'name' => [$required, 'string', 'max:100'],
            'currency_code' => ['sometimes', 'string', 'size:3', Rule::exists('currencies', 'code')],
            'prices_include_tax' => ['sometimes', 'boolean'],
        ];
    }
}

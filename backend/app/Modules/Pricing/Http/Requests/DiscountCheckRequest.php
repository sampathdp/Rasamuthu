<?php

namespace App\Modules\Pricing\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Preview of the discount-limit check sales invoicing applies to one chargeable line. Give
 * either discount_amount or discount_percent (of gross_amount).
 */
class DiscountCheckRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'product_id' => ['required', ...$this->publicIdRule('products')],
            'customer_id' => ['sometimes', 'nullable', ...$this->publicIdRule('customers')],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'gross_amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999999999'],
            'discount_amount' => ['required_without:discount_percent', 'prohibits:discount_percent', 'decimal:0,2', 'min:0', 'lte:gross_amount'],
            'discount_percent' => ['required_without:discount_amount', 'decimal:0,4', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'product_id' => ['products', 'product_id'],
            'customer_id' => ['customers', 'customer_id'],
        ]);
    }
}

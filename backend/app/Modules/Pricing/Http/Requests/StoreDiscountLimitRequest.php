<?php

namespace App\Modules\Pricing\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Pricing\Models\DiscountLimit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A maximum discount, optionally limited to a product, a customer and/or a customer category.
 * At least one of max_discount_percent and max_discount_amount (per line) is required.
 */
class StoreDiscountLimitRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $limit = $this->route('discountLimit');
        $limitId = $limit instanceof DiscountLimit ? $limit->id : null;
        $required = $limitId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('discount_limits', 'code')->ignore($limitId)],
            'name' => [$required, 'string', 'max:150'],
            'product_id' => ['sometimes', 'nullable', ...$this->publicIdRule('products')],
            'customer_id' => ['sometimes', 'nullable', ...$this->publicIdRule('customers')],
            'customer_category_id' => ['sometimes', 'nullable', ...$this->publicIdRule('customer_categories')],
            'max_discount_percent' => ['sometimes', 'nullable', 'decimal:0,4', 'min:0', 'max:100'],
            'max_discount_amount' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999999999999'],
            'effective_from' => [$required, 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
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
            'customer_category_id' => ['customer_categories', 'customer_category_id'],
        ]);
    }
}

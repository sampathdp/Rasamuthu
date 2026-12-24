<?php

namespace App\Modules\Products\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * References (category, units, tax category) are public ULIDs. The valuation method is not
 * accepted: it is fixed to FIFO (ADR-0014).
 */
class StoreProductRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $product = $this->route('product');
        $productId = $product instanceof Product ? $product->id : null;
        $required = $productId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', Rule::unique('products', 'code')->ignore($productId)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:60', Rule::unique('products', 'barcode')->ignore($productId)],
            'name' => [$required, 'string', 'max:200'],
            'branch_id' => ['sometimes', ...$this->publicIdRule('branches', 'is_active')],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category_id' => [$required, ...$this->publicIdRule('product_categories', 'is_active')],
            'product_type' => [$required, Rule::enum(ProductType::class)],
            'base_unit_id' => [$required, ...$this->publicIdRule('units_of_measure', 'is_active')],
            'sales_unit_id' => ['sometimes', 'nullable', ...$this->publicIdRule('units_of_measure', 'is_active')],
            'purchase_unit_id' => ['sometimes', 'nullable', ...$this->publicIdRule('units_of_measure', 'is_active')],
            'tax_category_id' => ['sometimes', 'nullable', ...$this->publicIdRule('tax_categories', 'is_active')],
            'is_stock_tracked' => ['sometimes', 'boolean'],
            'is_batch_tracked' => ['sometimes', 'boolean'],
            'is_sellable' => ['sometimes', 'boolean'],
            'is_purchasable' => ['sometimes', 'boolean'],
            'is_manufactured' => ['sometimes', 'boolean'],
            'net_weight_grams' => ['sometimes', 'nullable', 'decimal:0,4', 'min:0', 'max:9999999999'],
            'shelf_life_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'reorder_level' => ['sometimes', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'reorder_quantity' => ['sometimes', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'negative_stock_limit' => ['sometimes', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'standard_cost' => ['sometimes', 'decimal:0,6', 'min:0', 'max:999999999999'],
            // Giving goods away needs the free-issue permission, not only product editing.
            'free_issue' => [Rule::prohibitedIf(! $this->user()?->can('sales.free_issue.create')), 'sometimes', 'nullable', 'array'],
            'free_issue.buy_quantity' => ['required_with:free_issue', 'decimal:0,4', 'gt:0', 'max:99999999999999'],
            'free_issue.free_quantity' => ['required_with:free_issue', 'decimal:0,4', 'gt:0', 'max:99999999999999'],
            'free_issue.free_product_id' => ['nullable', ...$this->publicIdRule('products', 'status')],
            'free_issue.valid_from' => ['nullable', 'date_format:Y-m-d'],
            'free_issue.valid_to' => ['nullable', 'date_format:Y-m-d'],
            'units' => ['sometimes', 'array', 'max:20'],
            'units.*.unit_id' => ['required', 'distinct', ...$this->publicIdRule('units_of_measure', 'is_active')],
            'units.*.factor_to_base' => ['required', 'decimal:0,8', 'gt:0', 'max:999999999999'],
            'units.*.barcode' => ['nullable', 'string', 'max:60', 'distinct',
                Rule::unique('product_units', 'barcode')->when($productId !== null, fn ($rule) => $rule->whereNot('product_id', $productId))],
            'units.*.is_sales_unit' => ['sometimes', 'boolean'],
            'units.*.is_purchase_unit' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Validated input with ULIDs replaced by internal ids and column names.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $map = [
            'branch_id' => ['branches', 'branch_id'],
            'category_id' => ['product_categories', 'product_category_id'],
            'base_unit_id' => ['units_of_measure', 'base_unit_id'],
            'sales_unit_id' => ['units_of_measure', 'sales_unit_id'],
            'purchase_unit_id' => ['units_of_measure', 'purchase_unit_id'],
            'tax_category_id' => ['tax_categories', 'tax_category_id'],
        ];
        $data = $this->resolvePublicIds($this->validated(), $map);

        if (isset($data['free_issue'])) {
            $data['free_issue'] = $this->resolvePublicIds($data['free_issue'], ['free_product_id' => ['products', 'free_product_id']]);
        }

        if (isset($data['units'])) {
            $data['units'] = array_map(
                fn (array $unit): array => $this->resolvePublicIds($unit, ['unit_id' => ['units_of_measure', 'unit_id']]),
                $data['units'],
            );
        }

        return $data;
    }
}

<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Core\Http\PublicIdInput;
use Illuminate\Foundation\Http\FormRequest;

class StoreSalesInvoiceRequest extends FormRequest
{
    /**
     * References may be internal ids or public ULIDs during the ADR-0002 transition.
     */
    protected function prepareForValidation(): void
    {
        PublicIdInput::toInternalIds($this, [
            'branch_id' => 'branches',
            'customer_id' => 'customers',
            'warehouse_id' => 'warehouses',
            'sales_representative_id' => 'sales_representatives',
            'vehicle_id' => 'vehicles',
            'price_list_id' => 'price_lists',
            'items.*.product_id' => 'products',
            'items.*.unit_id' => 'units_of_measure',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'sale_type' => ['required', 'in:cash,credit'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'sales_representative_id' => ['nullable', 'integer', 'exists:sales_representatives,id'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'daily_sales_session_id' => ['nullable', 'integer', 'exists:daily_sales_sessions,id'],
            'price_list_id' => ['nullable', 'integer', 'exists:price_lists,id'],
            'invoice_discount_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            /** Post immediately after creation. */
            'post' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'integer', 'exists:units_of_measure,id'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            /** Optional price override (web only; must not be below the minimum price). */
            'items.*.unit_price' => ['nullable', 'decimal:0,4', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'decimal:0,4', 'between:0,100'],
            'items.*.discount_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'items.*.is_free_issue' => ['nullable', 'boolean'],
            'items.*.free_issue_scheme_id' => ['nullable', 'integer', 'exists:free_issue_schemes,id'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:inventory_batches,id'],
        ];
    }
}

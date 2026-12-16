<?php

namespace App\Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSalesReturnRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Without an invoice (goods sold before the system), give customer_id and warehouse_id.
            'sales_invoice_id' => ['required_without:customer_id', 'nullable', 'string', 'size:26', 'exists:sales_invoices,ulid'],
            'customer_id' => ['required_without:sales_invoice_id', 'prohibits:sales_invoice_id', 'string', 'size:26'],
            'warehouse_id' => ['required_with:customer_id', 'string', 'size:26'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.line_number' => ['required_with:sales_invoice_id', 'integer', 'min:1'],
            'items.*.product_id' => ['required_with:customer_id', 'string', 'size:26'],
            'items.*.unit_code' => ['required_with:customer_id', 'string', 'max:20'],
            'items.*.unit_price' => ['nullable', 'decimal:0,4', 'gt:0'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.stock_condition' => ['required', 'in:sellable,damaged,expired'],
        ];
    }
}

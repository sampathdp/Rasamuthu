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
            'sales_invoice_id' => ['required', 'string', 'size:26', 'exists:sales_invoices,ulid'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.line_number' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'items.*.stock_condition' => ['required', 'in:sellable,damaged,expired'],
        ];
    }
}

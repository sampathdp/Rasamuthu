<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Core\Http\PublicIdInput;
use Illuminate\Foundation\Http\FormRequest;

class StoreLoadingSheetRequest extends FormRequest
{
    /**
     * References may be internal ids or public ULIDs (ADR-0002).
     */
    protected function prepareForValidation(): void
    {
        PublicIdInput::toInternalIds($this, [
            'vehicle_id' => 'vehicles',
            'warehouse_id' => 'warehouses',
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
            /** load = main warehouse to vehicle, return = vehicle to warehouse, damage = vehicle to damaged warehouse. */
            'type' => ['required', 'in:load,return,damage'],
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            /** The warehouse on the other side of the vehicle: the source of a load, the destination of a return or damage. */
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'transfer_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:200', 'required_if:type,damage'],
            /** Issue immediately (moves the stock) instead of saving a draft. */
            'issue' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'integer', 'exists:units_of_measure,id'],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
        ];
    }
}

<?php

namespace App\Modules\Purchasing\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Creates or replaces a draft GRN. References are public ULIDs. The receiving warehouse
 * decides the branch.
 */
class StoreGoodsReceivedNoteRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', ...$this->publicIdRule('suppliers', 'status')],
            'warehouse_id' => ['required', ...$this->publicIdRule('warehouses', 'is_active')],
            'received_date' => ['required', 'date_format:Y-m-d'],
            'supplier_delivery_reference' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'distinct', ...$this->publicIdRule('products', 'status')],
            /** Unit the quantity is entered in; defaults to the product's base unit. */
            'items.*.unit_id' => ['nullable', ...$this->publicIdRule('units_of_measure', 'is_active')],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            /** Cost per entered unit, excluding supplier tax. */
            'items.*.unit_cost' => ['required', 'decimal:0,6', 'min:0'],
        ];
    }

    /**
     * @return array{supplier_id: int, warehouse_id: int, received_date: string, supplier_delivery_reference?: string|null, notes?: string|null, items: list<array{product_id: int, unit_id: int|null, quantity: string, unit_cost: string}>}
     */
    public function payload(): array
    {
        $data = $this->resolvePublicIds($this->validated(), [
            'supplier_id' => ['suppliers', 'supplier_id'],
            'warehouse_id' => ['warehouses', 'warehouse_id'],
        ]);

        $productIds = DB::table('products')->whereIn('ulid', array_column($data['items'], 'product_id'))->pluck('id', 'ulid');
        $unitUlids = array_filter(array_column($data['items'], 'unit_id'));
        $unitIds = $unitUlids === [] ? collect() : DB::table('units_of_measure')->whereIn('ulid', $unitUlids)->pluck('id', 'ulid');

        $data['items'] = array_map(fn (array $item): array => [
            'product_id' => (int) $productIds[$item['product_id']],
            'unit_id' => isset($item['unit_id']) ? (int) $unitIds[$item['unit_id']] : null,
            'quantity' => (string) $item['quantity'],
            'unit_cost' => (string) $item['unit_cost'],
        ], array_values($data['items']));

        return $data;
    }
}

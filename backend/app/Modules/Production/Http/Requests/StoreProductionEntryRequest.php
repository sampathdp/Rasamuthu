<?php

namespace App\Modules\Production\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Creates or replaces a draft production entry. References are public ULIDs. The receiving
 * warehouse decides the branch.
 */
class StoreProductionEntryRequest extends FormRequest
{
    use ResolvesPublicIds;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', ...$this->publicIdRule('warehouses', 'is_active')],
            'production_date' => ['required', 'date_format:Y-m-d'],
            'batch_reference' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'distinct', ...$this->publicIdRule('products', 'status')],
            /** Unit the quantity is entered in; defaults to the product's base unit. */
            'items.*.unit_id' => ['nullable', ...$this->publicIdRule('units_of_measure', 'is_active')],
            'items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            /** Cost per entered unit of the goods made. */
            'items.*.unit_cost' => ['required', 'decimal:0,6', 'min:0'],
            /** Sale price of this batch per entered unit. A list left out takes its current price. */
            'items.*.prices' => ['sometimes', 'array', 'max:50'],
            'items.*.prices.*.price_list_id' => ['required', ...$this->publicIdRule('price_lists', 'is_active')],
            'items.*.prices.*.price' => ['nullable', 'decimal:0,4', 'min:0', 'max:99999999999999'],
        ];
    }

    /**
     * @return array{warehouse_id: int, production_date: string, batch_reference?: string|null, notes?: string|null, items: list<array{product_id: int, unit_id: int|null, quantity: string, unit_cost: string, prices: array<int, string|null>}>}
     */
    public function payload(): array
    {
        $data = $this->resolvePublicIds($this->validated(), [
            'warehouse_id' => ['warehouses', 'warehouse_id'],
        ]);

        $productIds = DB::table('products')->whereIn('ulid', array_column($data['items'], 'product_id'))->pluck('id', 'ulid');
        $unitUlids = array_filter(array_column($data['items'], 'unit_id'));
        $unitIds = $unitUlids === [] ? collect() : DB::table('units_of_measure')->whereIn('ulid', $unitUlids)->pluck('id', 'ulid');

        $priceListIds = DB::table('price_lists')->pluck('id', 'ulid');

        $data['items'] = array_map(fn (array $item): array => [
            'product_id' => (int) $productIds[$item['product_id']],
            'unit_id' => isset($item['unit_id']) ? (int) $unitIds[$item['unit_id']] : null,
            'quantity' => (string) $item['quantity'],
            'unit_cost' => (string) $item['unit_cost'],
            // Price list id => price. A null price clears the price of that list.
            'prices' => collect($item['prices'] ?? [])->mapWithKeys(fn (array $price): array => [
                (int) $priceListIds[$price['price_list_id']] => isset($price['price']) ? (string) $price['price'] : null,
            ])->all(),
        ], array_values($data['items']));

        return $data;
    }
}

<?php

namespace App\Modules\Warehouses\Http\Requests;

use App\Modules\Core\Http\Requests\Concerns\ResolvesPublicIds;
use App\Modules\Identity\Models\User;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The warehouse inventory account decides where stock postings go
 * (InventoryAccountResolver), so setting it also requires "accounting.accounts.manage".
 */
class StoreWarehouseRequest extends FormRequest
{
    use ResolvesPublicIds;

    public function authorize(): bool
    {
        if (! $this->has('inventory_account_id')) {
            return true;
        }

        $user = $this->user();

        return $user instanceof User && $user->hasPermission('accounting.accounts.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $warehouse = $this->route('warehouse');
        $warehouseId = $warehouse instanceof Warehouse ? $warehouse->id : null;
        $required = $warehouseId === null ? 'required' : 'sometimes';

        return [
            'code' => [$warehouseId === null ? 'nullable' : 'sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('warehouses', 'code')->ignore($warehouseId)],
            'name' => [$required, 'string', 'max:150'],
            'branch_id' => [$required, ...$this->publicIdRule('branches', 'is_active')],
            'warehouse_type' => [$required, Rule::enum(WarehouseType::class)],
            'vehicle_id' => ['sometimes', 'nullable', ...$this->publicIdRule('vehicles', 'status')],
            'allow_negative_stock' => ['sometimes', 'boolean'],
            'is_sellable_stock' => ['sometimes', 'boolean'],
            'inventory_account_id' => ['sometimes', 'nullable', ...$this->publicIdRule('accounts', 'is_active')],
            'address' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->resolvePublicIds($this->validated(), [
            'branch_id' => ['branches', 'branch_id'],
            'vehicle_id' => ['vehicles', 'vehicle_id'],
            'inventory_account_id' => ['accounts', 'inventory_account_id'],
        ]);
    }
}

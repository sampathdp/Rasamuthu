<?php

namespace App\Modules\Warehouses\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for warehouse master data. Stock itself is only ever changed by
 * InventoryLedgerService; this service never touches the ledger or its projections.
 *
 * Once stock has moved through a warehouse, its branch, type, vehicle and inventory account
 * are locked: the history (and the GL inventory balance) belongs to those values.
 * A warehouse that still holds stock cannot be deactivated, because the ledger refuses
 * movements in inactive warehouses and the stock would be stranded.
 */
class WarehouseService
{
    /** Fields locked once the warehouse has stock movements. */
    private const LEDGER_LOCKED_FIELDS = ['branch_id', 'warehouse_type', 'vehicle_id', 'inventory_account_id'];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Warehouse
    {
        return DB::transaction(function () use ($data): Warehouse {
            $data = $this->numbers->withMasterCode($data, 'warehouse', 'warehouses');
            $warehouse = new Warehouse($data + ['is_active' => true]);
            $this->assertVehicleRules($warehouse);
            $warehouse->save();
            $warehouse->refresh();

            $this->auditLogger->record('warehouse_created', 'master_data', $warehouse, newValues: $warehouse->only(array_keys($data)));

            return $warehouse;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Warehouse $warehouse, array $data): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $data): Warehouse {
            $warehouse = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $warehouse->fill($data);

            $locked = array_values(array_filter(self::LEDGER_LOCKED_FIELDS, fn (string $field): bool => $warehouse->isDirty($field)));
            if ($locked !== [] && DB::table('stock_movements')->where('warehouse_id', $warehouse->id)->exists()) {
                throw new BusinessRuleException('WAREHOUSE_HAS_STOCK_HISTORY', "Warehouse {$warehouse->code} has stock movements; its branch, type, vehicle and inventory account can no longer change.", ['fields' => $locked], 409);
            }
            $this->assertVehicleRules($warehouse);

            if ($warehouse->isDirty()) {
                $event = $warehouse->isDirty('allow_negative_stock') ? 'warehouse_negative_stock_policy_changed' : 'warehouse_updated';
                $this->auditLogger->recordModelChanges($event, 'master_data', $warehouse);
                $warehouse->save();
            }

            return $warehouse;
        });
    }

    public function setActive(Warehouse $warehouse, bool $active): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $active): Warehouse {
            $warehouse = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            if ($warehouse->is_active === $active) {
                return $warehouse;
            }

            if (! $active && DB::table('inventory_balances')->where('warehouse_id', $warehouse->id)->where('quantity_on_hand', '<>', 0)->exists()) {
                throw new BusinessRuleException('WAREHOUSE_HAS_STOCK', "Warehouse {$warehouse->code} still holds stock. Transfer or adjust it to zero before deactivating.", status: 409);
            }

            $warehouse->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'warehouse_activated' : 'warehouse_deactivated', 'master_data', $warehouse);
            $warehouse->save();

            return $warehouse;
        });
    }

    /**
     * ADR-0011: a vehicle warehouse belongs to exactly one vehicle of the same branch; other
     * warehouse types have no vehicle.
     */
    private function assertVehicleRules(Warehouse $warehouse): void
    {
        if ($warehouse->warehouse_type !== WarehouseType::Vehicle) {
            if ($warehouse->vehicle_id !== null) {
                throw new BusinessRuleException('WAREHOUSE_VEHICLE_NOT_ALLOWED', 'Only warehouses of type "vehicle" can be linked to a vehicle.');
            }

            return;
        }

        if ($warehouse->vehicle_id === null) {
            throw new BusinessRuleException('WAREHOUSE_VEHICLE_REQUIRED', 'A warehouse of type "vehicle" must be linked to a vehicle.');
        }

        $vehicle = Vehicle::query()->findOrFail($warehouse->vehicle_id);
        if ((int) $vehicle->branch_id !== (int) $warehouse->branch_id) {
            throw new BusinessRuleException('WAREHOUSE_VEHICLE_BRANCH_MISMATCH', "Vehicle {$vehicle->code} belongs to another branch.");
        }

        $taken = Warehouse::query()->where('vehicle_id', $vehicle->id)
            ->when($warehouse->exists, fn ($query) => $query->whereKeyNot($warehouse->id))
            ->value('code');
        if ($taken !== null) {
            throw new BusinessRuleException('VEHICLE_ALREADY_HAS_WAREHOUSE', "Vehicle {$vehicle->code} already has warehouse {$taken}.");
        }
    }
}

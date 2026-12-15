<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\User;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Row-level scope for stock. A user holding "inventory.view_all" sees every warehouse. Anyone
 * else (a sales representative) sees only the vehicle warehouse of the vehicle currently assigned
 * to their own representative record. A user with no representative or no assigned vehicle
 * reaches no warehouse at all, so main-warehouse and other vehicles' stock never leaves the
 * server for them.
 */
class InventoryVisibility
{
    public function seesEverything(User $user): bool
    {
        return $user->hasPermission('inventory.view_all');
    }

    /**
     * Null when the user may see every warehouse, otherwise the ids they are limited to (possibly empty).
     *
     * @return list<int>|null
     */
    public function restrictedWarehouseIds(User $user): ?array
    {
        if ($this->seesEverything($user)) {
            return null;
        }

        return $this->ownVehicleWarehouseIds($user);
    }

    /**
     * Vehicle warehouses of the vehicles currently assigned to the user's representative.
     *
     * @return list<int>
     */
    public function ownVehicleWarehouseIds(User $user): array
    {
        $representativeId = $this->representativeId($user);
        if ($representativeId === null) {
            return [];
        }

        return DB::table('vehicle_assignments as va')
            ->join('warehouses as w', 'w.vehicle_id', '=', 'va.vehicle_id')
            ->where('va.sales_representative_id', $representativeId)
            ->whereNull('va.assigned_to')
            ->where('w.warehouse_type', WarehouseType::Vehicle->value)
            ->whereNull('w.deleted_at')
            ->orderBy('w.id')
            ->pluck('w.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Scope for the warehouse master-data list: only linked representatives are narrowed to their
     * own vehicle. Office users keep the full list the document forms need to pick a warehouse.
     *
     * @return list<int>|null
     */
    public function restrictedMasterWarehouseIds(User $user): ?array
    {
        return $this->isRestrictedRepresentative($user) ? $this->ownVehicleWarehouseIds($user) : null;
    }

    public function canSeeWarehouse(User $user, int $warehouseId): bool
    {
        $ids = $this->restrictedMasterWarehouseIds($user);

        return $ids === null || in_array($warehouseId, $ids, true);
    }

    public function representativeId(User $user): ?int
    {
        $id = SalesRepresentative::query()->where('user_id', $user->id)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * A representative: a user linked to a sales representative who may not see all stock.
     * Only these users are bound to their own vehicle when billing.
     */
    public function isRestrictedRepresentative(User $user): bool
    {
        return ! $this->seesEverything($user) && $this->representativeId($user) !== null;
    }

    /**
     * A restricted representative may bill only from the vehicle assigned to them.
     *
     * @throws BusinessRuleException when the warehouse is not their own vehicle stock
     */
    public function assertMaySellFrom(User $user, int $warehouseId): void
    {
        if (! $this->isRestrictedRepresentative($user)) {
            return;
        }

        $own = $this->ownVehicleWarehouseIds($user);
        if ($own === []) {
            throw new BusinessRuleException('NO_VEHICLE_STOCK', 'No vehicle is assigned to you, so there is no stock to sell from.', status: 403);
        }
        if (! in_array($warehouseId, $own, true)) {
            throw new BusinessRuleException('WAREHOUSE_NOT_ALLOWED', 'You can only sell from the stock of your own vehicle.', status: 403);
        }
    }

    /**
     * The warehouse a restricted representative bills from by default (null when unrestricted or none).
     */
    public function ownSalesWarehouse(User $user): ?Warehouse
    {
        if (! $this->isRestrictedRepresentative($user)) {
            return null;
        }
        $ids = $this->ownVehicleWarehouseIds($user);

        return $ids === [] ? null : Warehouse::query()->find($ids[0]);
    }
}

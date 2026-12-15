<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\User;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;

/**
 * Row-level scope for stock. A user holding "inventory.view_all" sees every warehouse. Anyone
 * else (a sales representative) sees only the warehouse of their own representative record. A user
 * with no representative reaches no warehouse at all, so main-warehouse and other
 * representatives' stock never leaves the server for them.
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

        return $this->ownWarehouseIds($user);
    }

    /**
     * The stock warehouse of the user's own representative record.
     *
     * @return list<int>
     */
    public function ownWarehouseIds(User $user): array
    {
        $representativeId = $this->representativeId($user);
        if ($representativeId === null) {
            return [];
        }

        return Warehouse::query()
            ->where('sales_representative_id', $representativeId)
            ->where('warehouse_type', WarehouseType::Representative->value)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Scope for the warehouse master-data list: only linked representatives are narrowed to their
     * own stock. Office users keep the full list the document forms need to pick a warehouse.
     *
     * @return list<int>|null
     */
    public function restrictedMasterWarehouseIds(User $user): ?array
    {
        return $this->isRestrictedRepresentative($user) ? $this->ownWarehouseIds($user) : null;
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
     * Only these users are bound to their own stock when billing.
     */
    public function isRestrictedRepresentative(User $user): bool
    {
        return ! $this->seesEverything($user) && $this->representativeId($user) !== null;
    }

    /**
     * A restricted representative may bill only from their own stock.
     *
     * @throws BusinessRuleException when the warehouse is not their own stock
     */
    public function assertMaySellFrom(User $user, int $warehouseId): void
    {
        if (! $this->isRestrictedRepresentative($user)) {
            return;
        }

        $own = $this->ownWarehouseIds($user);
        if ($own === []) {
            throw new BusinessRuleException('NO_REPRESENTATIVE_STOCK', 'You have no stock account, so there is no stock to sell from.', status: 403);
        }
        if (! in_array($warehouseId, $own, true)) {
            throw new BusinessRuleException('WAREHOUSE_NOT_ALLOWED', 'You can only sell from your own stock.', status: 403);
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
        $ids = $this->ownWarehouseIds($user);

        return $ids === [] ? null : Warehouse::query()->find($ids[0]);
    }
}

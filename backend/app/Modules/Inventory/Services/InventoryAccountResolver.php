<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Warehouses\Models\Warehouse;

/**
 * Inventory GL account for a warehouse: the warehouse override if set (e.g. a separate
 * "Raw material stock" account), otherwise the default Inventory mapping.
 */
class InventoryAccountResolver
{
    public function __construct(private readonly AccountResolver $accounts) {}

    public function forWarehouse(Warehouse $warehouse): int
    {
        return $warehouse->inventory_account_id !== null
            ? (int) $warehouse->inventory_account_id
            : $this->accounts->idFor(AccountMappingKey::Inventory);
    }
}

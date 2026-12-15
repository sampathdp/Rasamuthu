<?php

namespace App\Modules\Warehouses\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for warehouse master data. Stock itself is only ever changed by
 * InventoryLedgerService; this service never touches the ledger or its projections.
 *
 * Once stock has moved through a warehouse, its branch, type, representative and inventory account
 * are locked: the history (and the GL inventory balance) belongs to those values.
 * A warehouse that still holds stock cannot be deactivated, because the ledger refuses
 * movements in inactive warehouses and the stock would be stranded.
 */
class WarehouseService
{
    /** Fields locked once the warehouse has stock movements. */
    private const LEDGER_LOCKED_FIELDS = ['branch_id', 'warehouse_type', 'sales_representative_id', 'inventory_account_id'];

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
            $this->assertRepresentativeRules($warehouse);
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
                throw new BusinessRuleException('WAREHOUSE_HAS_STOCK_HISTORY', "Warehouse {$warehouse->code} has stock movements; its branch, type, representative and inventory account can no longer change.", ['fields' => $locked], 409);
            }
            $this->assertRepresentativeRules($warehouse);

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
     * A representative warehouse belongs to exactly one representative of the same branch; other
     * warehouse types have no representative.
     */
    private function assertRepresentativeRules(Warehouse $warehouse): void
    {
        if ($warehouse->warehouse_type !== WarehouseType::Representative) {
            if ($warehouse->sales_representative_id !== null) {
                throw new BusinessRuleException('WAREHOUSE_REPRESENTATIVE_NOT_ALLOWED', 'Only warehouses of type "representative" can be linked to a sales representative.');
            }

            return;
        }

        if ($warehouse->sales_representative_id === null) {
            throw new BusinessRuleException('WAREHOUSE_REPRESENTATIVE_REQUIRED', 'A warehouse of type "representative" must be linked to a sales representative.');
        }

        $representative = SalesRepresentative::query()->findOrFail($warehouse->sales_representative_id);
        if ((int) $representative->branch_id !== (int) $warehouse->branch_id) {
            throw new BusinessRuleException('WAREHOUSE_REPRESENTATIVE_BRANCH_MISMATCH', "Representative {$representative->code} belongs to another branch.");
        }

        $taken = Warehouse::query()->where('sales_representative_id', $representative->id)
            ->when($warehouse->exists, fn ($query) => $query->whereKeyNot($warehouse->id))
            ->value('code');
        if ($taken !== null) {
            throw new BusinessRuleException('REPRESENTATIVE_ALREADY_HAS_WAREHOUSE', "Representative {$representative->code} already has warehouse {$taken}.");
        }
    }
}

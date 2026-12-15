<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Services\SalesRepresentativeService;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Loading sheets: the paperwork around moving stock between a warehouse and a sales representative's own stock.
 *
 *  - load:   main warehouse -> representative      (transfer_type representative_load,   number LS-)
 *  - return: representative -> main warehouse      (transfer_type representative_unload, number VRT-)
 *  - damage: representative -> damaged warehouse   (transfer_type representative_damage, number VDM-)
 *
 * Stock moves when a sheet is issued, through StockTransferService (same ledger, costing and
 * journals as every other transfer). A load then waits for the representative's confirmation of
 * receipt; the confirmation never changes stock.
 */
class LoadingSheetService
{
    public const TYPES = [
        'load' => ['transfer_type' => 'representative_load', 'number' => 'loading_sheet'],
        'return' => ['transfer_type' => 'representative_unload', 'number' => 'representative_return'],
        'damage' => ['transfer_type' => 'representative_damage', 'number' => 'representative_damage'],
    ];

    public function __construct(
        private readonly StockTransferService $transfers,
        private readonly SalesRepresentativeService $representatives,
        private readonly DocumentNumberService $numbers,
        private readonly InventoryVisibility $visibility,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{type: string, sales_representative_id: int, warehouse_id: int, transfer_date: string, notes?: string|null, reason?: string|null, issue?: bool, items: array<array-key, array{product_id: int, unit_id: int, quantity: string}>}  $data
     */
    public function create(array $data): StockTransfer
    {
        $type = self::TYPES[$data['type']] ?? throw new BusinessRuleException('UNKNOWN_SHEET_TYPE', 'Unknown loading sheet type.');

        return DB::transaction(function () use ($data, $type): StockTransfer {
            $representative = SalesRepresentative::query()->findOrFail($data['sales_representative_id']);
            $ownWarehouse = $this->representatives->ensureWarehouse($representative);
            $other = Warehouse::query()->findOrFail($data['warehouse_id']);
            $this->assertWarehouses($data['type'], $representative, $ownWarehouse, $other);

            $isLoad = $data['type'] === 'load';
            $transfer = $this->transfers->createDraft([
                'branch_id' => (int) $representative->branch_id,
                'source_warehouse_id' => $isLoad ? $other->id : $ownWarehouse->id,
                'destination_warehouse_id' => $isLoad ? $ownWarehouse->id : $other->id,
                'transfer_date' => $data['transfer_date'],
                'transfer_type' => $type['transfer_type'],
                'notes' => $data['notes'] ?? null,
                'items' => $data['items'],
            ]);

            $transfer->forceFill([
                'loading_sheet_number' => $this->numbers->next($type['number'], $data['transfer_date'], (int) $representative->branch_id),
                'sales_representative_id' => $representative->id,
                'reason' => $data['reason'] ?? null,
            ])->save();
            $this->auditLogger->record('loading_sheet_created', 'inventory', $transfer, newValues: [
                'number' => $transfer->loading_sheet_number, 'type' => $data['type'], 'representative' => $representative->code,
            ]);

            return ($data['issue'] ?? false) ? $this->issue($transfer) : $transfer;
        });
    }

    /**
     * Issues the sheet: moves the stock. A load then waits for the representative's confirmation;
     * returns and damage hand-overs are confirmed by the warehouse staff issuing them.
     */
    public function issue(StockTransfer $sheet): StockTransfer
    {
        $this->assertIsSheet($sheet);

        return DB::transaction(function () use ($sheet): StockTransfer {
            $posted = $this->transfers->post($sheet);
            $isLoad = $posted->transfer_type === 'representative_load';
            $posted->forceFill($isLoad
                ? ['confirmation_status' => 'pending']
                : ['confirmation_status' => 'confirmed', 'received_by' => Auth::id(), 'confirmed_at' => now()])->save();
            $this->auditLogger->record('loading_sheet_issued', 'inventory', $posted, newValues: ['number' => $posted->loading_sheet_number]);

            return $posted;
        });
    }

    /**
     * The representative acknowledges receipt of a load. Only the representative's own
     * sheets can be confirmed, and only once.
     */
    public function confirm(StockTransfer $sheet, User $user): StockTransfer
    {
        $this->assertIsSheet($sheet);

        return DB::transaction(function () use ($sheet, $user): StockTransfer {
            /** @var StockTransfer $locked */
            $locked = StockTransfer::query()->lockForUpdate()->findOrFail($sheet->id);

            if (! $this->visibility->canSeeWarehouse($user, (int) $locked->destination_warehouse_id)) {
                throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
            }
            if ($locked->transfer_type !== 'representative_load' || $locked->status !== StockDocumentStatus::Posted) {
                throw new BusinessRuleException('SHEET_NOT_CONFIRMABLE', "Loading sheet {$locked->loading_sheet_number} is not an issued load.", status: 409);
            }
            if ($locked->confirmation_status !== 'pending') {
                throw new BusinessRuleException('SHEET_ALREADY_CONFIRMED', "Loading sheet {$locked->loading_sheet_number} is already confirmed.", status: 409);
            }

            $locked->forceFill(['confirmation_status' => 'confirmed', 'received_by' => $user->id, 'confirmed_at' => now()])->save();
            $this->auditLogger->record('loading_sheet_confirmed', 'inventory', $locked, newValues: ['number' => $locked->loading_sheet_number]);

            return $locked;
        });
    }

    private function assertIsSheet(StockTransfer $sheet): void
    {
        if ($sheet->loading_sheet_number === null) {
            throw new BusinessRuleException('NOT_FOUND', 'The requested resource was not found.', status: 404);
        }
    }

    private function assertWarehouses(string $type, SalesRepresentative $representative, Warehouse $ownWarehouse, Warehouse $other): void
    {
        if (! $ownWarehouse->is_active) {
            throw new BusinessRuleException('WAREHOUSE_NOT_ACTIVE', "The stock account of representative {$representative->code} is inactive.", status: 409);
        }
        if ($other->warehouse_type === WarehouseType::Representative) {
            throw new BusinessRuleException('REPRESENTATIVE_TO_REPRESENTATIVE', 'Stock moves between a representative and a warehouse, not between two representatives.');
        }
        if ((int) $other->branch_id !== (int) $representative->branch_id) {
            throw new BusinessRuleException('WAREHOUSE_BRANCH_MISMATCH', "Warehouse {$other->code} belongs to another branch than representative {$representative->code}.");
        }
        if ($type === 'damage' && $other->warehouse_type !== WarehouseType::Damaged) {
            throw new BusinessRuleException('NOT_A_DAMAGED_WAREHOUSE', "Damaged stock must go to a warehouse of type \"damaged\"; {$other->code} is not one.");
        }
        if ($type !== 'damage' && $other->warehouse_type === WarehouseType::Damaged) {
            throw new BusinessRuleException('DAMAGED_WAREHOUSE_NOT_ALLOWED', 'Loads and returns use a normal warehouse; use a damage sheet for the damaged warehouse.');
        }
    }
}

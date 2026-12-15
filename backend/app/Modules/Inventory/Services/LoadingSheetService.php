<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Enums\StockDocumentStatus;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Vehicles\Models\VehicleAssignment;
use App\Modules\Vehicles\Services\VehicleService;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Loading sheets: the paperwork around moving stock between a warehouse and a vehicle.
 *
 *  - load:   main warehouse -> vehicle      (transfer_type vehicle_load,   number LS-)
 *  - return: vehicle -> main warehouse      (transfer_type vehicle_unload, number VRT-)
 *  - damage: vehicle -> damaged warehouse   (transfer_type vehicle_damage, number VDM-)
 *
 * Stock moves when a sheet is issued, through StockTransferService (same ledger, costing and
 * journals as every other transfer). A load then waits for the representative's confirmation of
 * receipt; the confirmation never changes stock.
 */
class LoadingSheetService
{
    public const TYPES = [
        'load' => ['transfer_type' => 'vehicle_load', 'number' => 'loading_sheet'],
        'return' => ['transfer_type' => 'vehicle_unload', 'number' => 'vehicle_return'],
        'damage' => ['transfer_type' => 'vehicle_damage', 'number' => 'vehicle_damage'],
    ];

    public function __construct(
        private readonly StockTransferService $transfers,
        private readonly VehicleService $vehicles,
        private readonly DocumentNumberService $numbers,
        private readonly InventoryVisibility $visibility,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{type: string, vehicle_id: int, warehouse_id: int, transfer_date: string, notes?: string|null, reason?: string|null, issue?: bool, items: array<array-key, array{product_id: int, unit_id: int, quantity: string}>}  $data
     */
    public function create(array $data): StockTransfer
    {
        $type = self::TYPES[$data['type']] ?? throw new BusinessRuleException('UNKNOWN_SHEET_TYPE', 'Unknown loading sheet type.');

        return DB::transaction(function () use ($data, $type): StockTransfer {
            $vehicle = Vehicle::query()->findOrFail($data['vehicle_id']);
            $vehicleWarehouse = $this->vehicles->ensureWarehouse($vehicle);
            $other = Warehouse::query()->findOrFail($data['warehouse_id']);
            $this->assertWarehouses($data['type'], $vehicle, $vehicleWarehouse, $other);

            $assignment = $this->openAssignment($vehicle);
            if ($data['type'] === 'load' && $assignment === null) {
                throw new BusinessRuleException('VEHICLE_NOT_ASSIGNED', "Vehicle {$vehicle->code} has no sales representative assigned; assign one before loading it.", status: 409);
            }

            $isLoad = $data['type'] === 'load';
            $transfer = $this->transfers->createDraft([
                'branch_id' => (int) $vehicle->branch_id,
                'source_warehouse_id' => $isLoad ? $other->id : $vehicleWarehouse->id,
                'destination_warehouse_id' => $isLoad ? $vehicleWarehouse->id : $other->id,
                'transfer_date' => $data['transfer_date'],
                'transfer_type' => $type['transfer_type'],
                'notes' => $data['notes'] ?? null,
                'items' => $data['items'],
            ]);

            $transfer->forceFill([
                'loading_sheet_number' => $this->numbers->next($type['number'], $data['transfer_date'], (int) $vehicle->branch_id),
                'vehicle_id' => $vehicle->id,
                'sales_representative_id' => $assignment?->sales_representative_id,
                'reason' => $data['reason'] ?? null,
            ])->save();
            $this->auditLogger->record('loading_sheet_created', 'inventory', $transfer, newValues: [
                'number' => $transfer->loading_sheet_number, 'type' => $data['type'], 'vehicle' => $vehicle->code,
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
            $isLoad = $posted->transfer_type === 'vehicle_load';
            $posted->forceFill($isLoad
                ? ['confirmation_status' => 'pending']
                : ['confirmation_status' => 'confirmed', 'received_by' => Auth::id(), 'confirmed_at' => now()])->save();
            $this->auditLogger->record('loading_sheet_issued', 'inventory', $posted, newValues: ['number' => $posted->loading_sheet_number]);

            return $posted;
        });
    }

    /**
     * The representative acknowledges receipt of a load. Only the assigned representative's own
     * vehicle sheets can be confirmed, and only once.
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
            if ($locked->transfer_type !== 'vehicle_load' || $locked->status !== StockDocumentStatus::Posted) {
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

    private function assertWarehouses(string $type, Vehicle $vehicle, Warehouse $vehicleWarehouse, Warehouse $other): void
    {
        if (! $vehicleWarehouse->is_active) {
            throw new BusinessRuleException('WAREHOUSE_NOT_ACTIVE', "The stock account of vehicle {$vehicle->code} is inactive.", status: 409);
        }
        if ($other->warehouse_type === WarehouseType::Vehicle) {
            throw new BusinessRuleException('VEHICLE_TO_VEHICLE', 'Stock moves between a vehicle and a warehouse, not between two vehicles.');
        }
        if ((int) $other->branch_id !== (int) $vehicle->branch_id) {
            throw new BusinessRuleException('WAREHOUSE_BRANCH_MISMATCH', "Warehouse {$other->code} belongs to another branch than vehicle {$vehicle->code}.");
        }
        if ($type === 'damage' && $other->warehouse_type !== WarehouseType::Damaged) {
            throw new BusinessRuleException('NOT_A_DAMAGED_WAREHOUSE', "Damaged stock must go to a warehouse of type \"damaged\"; {$other->code} is not one.");
        }
        if ($type !== 'damage' && $other->warehouse_type === WarehouseType::Damaged) {
            throw new BusinessRuleException('DAMAGED_WAREHOUSE_NOT_ALLOWED', 'Loads and returns use a normal warehouse; use a damage sheet for the damaged warehouse.');
        }
    }

    private function openAssignment(Vehicle $vehicle): ?VehicleAssignment
    {
        return VehicleAssignment::query()->where('vehicle_id', $vehicle->id)->whereNull('assigned_to')->orderByDesc('assigned_from')->first();
    }
}

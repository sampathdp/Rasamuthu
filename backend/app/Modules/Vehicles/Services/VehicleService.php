<?php

namespace App\Modules\Vehicles\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Vehicles\Models\Vehicle;
use App\Modules\Vehicles\Models\VehicleAssignment;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for vehicles and their assignment history (vehicle_assignments).
 *
 * At most one assignment per vehicle is open (assigned_to = null). Assigning closes the open
 * one and opens the new one in the same transaction, under a row lock on the vehicle, so two
 * concurrent assignments cannot both stay open. GPS tracking is not handled here.
 */
class VehicleService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Vehicle
    {
        return DB::transaction(function () use ($data): Vehicle {
            $data = $this->numbers->withMasterCode($data, 'vehicle', 'vehicles');
            $vehicle = Vehicle::query()->create($data + ['status' => MasterDataStatus::Active->value])->refresh();
            $this->auditLogger->record('vehicle_created', 'master_data', $vehicle, newValues: $vehicle->only(array_keys($data)));
            $this->ensureWarehouse($vehicle);

            return $vehicle;
        });
    }

    /**
     * Every vehicle carries its own stock account: a warehouse of type "vehicle" (ADR-0011).
     * Idempotent; creates it on first call and returns the existing one afterwards.
     */
    public function ensureWarehouse(Vehicle $vehicle): Warehouse
    {
        $existing = Warehouse::query()->withTrashed()->where('vehicle_id', $vehicle->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $data = $this->numbers->withMasterCode([], 'warehouse', 'warehouses');

        return Warehouse::query()->create($data + [
            'branch_id' => $vehicle->branch_id,
            'name' => "Vehicle {$vehicle->registration_number}",
            'warehouse_type' => WarehouseType::Vehicle,
            'vehicle_id' => $vehicle->id,
            'is_sellable_stock' => true,
            'allow_negative_stock' => false,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Vehicle $vehicle, array $data): Vehicle
    {
        return DB::transaction(function () use ($vehicle, $data): Vehicle {
            $vehicle = Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            $vehicle->fill($data);

            if ($vehicle->isDirty('branch_id') && $vehicle->warehouse()->exists()) {
                throw new BusinessRuleException('VEHICLE_HAS_WAREHOUSE', "Vehicle {$vehicle->code} carries stock in its own warehouse; it cannot move to another branch.", status: 409);
            }

            if ($vehicle->isDirty()) {
                $this->auditLogger->recordModelChanges('vehicle_updated', 'master_data', $vehicle);
                $vehicle->save();
            }

            return $vehicle;
        });
    }

    public function setStatus(Vehicle $vehicle, MasterDataStatus $status): Vehicle
    {
        return DB::transaction(function () use ($vehicle, $status): Vehicle {
            $vehicle = Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            if ($vehicle->status === $status->value) {
                return $vehicle;
            }
            if ($status === MasterDataStatus::Inactive && $this->openAssignment($vehicle) !== null) {
                throw new BusinessRuleException('VEHICLE_ASSIGNED', "Vehicle {$vehicle->code} is assigned. End the assignment before deactivating it.", status: 409);
            }

            $vehicle->status = $status->value;
            $this->auditLogger->recordModelChanges($status === MasterDataStatus::Active ? 'vehicle_activated' : 'vehicle_deactivated', 'master_data', $vehicle);
            $vehicle->save();

            return $vehicle;
        });
    }

    /**
     * Assigns the vehicle to a representative (and optionally a route and driver), closing
     * the currently open assignment at the same moment.
     *
     * @param  array{sales_representative_id: int, sales_route_id?: int|null, driver_name?: string|null, notes?: string|null, assigned_from?: string|null}  $data
     */
    public function assign(Vehicle $vehicle, array $data): VehicleAssignment
    {
        return DB::transaction(function () use ($vehicle, $data): VehicleAssignment {
            $vehicle = Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            if ($vehicle->status !== MasterDataStatus::Active->value) {
                throw new BusinessRuleException('VEHICLE_NOT_ACTIVE', "Vehicle {$vehicle->code} is not active.");
            }

            $from = isset($data['assigned_from']) ? CarbonImmutable::parse($data['assigned_from']) : CarbonImmutable::now();
            $previous = $this->openAssignment($vehicle);
            if ($previous !== null) {
                if (! $from->greaterThan($previous->assigned_from)) {
                    throw new BusinessRuleException('ASSIGNMENT_OVERLAP', 'The new assignment must start after the current assignment started.');
                }
                $previous->update(['assigned_to' => $from]);
            }

            $assignment = $vehicle->assignments()->create([
                'sales_representative_id' => $data['sales_representative_id'],
                'sales_route_id' => $data['sales_route_id'] ?? null,
                'driver_name' => $data['driver_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'assigned_from' => $from,
            ]);

            $this->auditLogger->record('vehicle_assigned', 'master_data', $vehicle,
                $previous === null ? null : ['sales_representative_id' => $previous->sales_representative_id, 'sales_route_id' => $previous->sales_route_id, 'driver_name' => $previous->driver_name],
                ['sales_representative_id' => $assignment->sales_representative_id, 'sales_route_id' => $assignment->sales_route_id, 'driver_name' => $assignment->driver_name, 'assigned_from' => $from->toIso8601ZuluString()],
            );

            return $assignment;
        });
    }

    /**
     * Ends the open assignment, if any.
     */
    public function endAssignment(Vehicle $vehicle, ?string $endedAt = null): VehicleAssignment
    {
        return DB::transaction(function () use ($vehicle, $endedAt): VehicleAssignment {
            $vehicle = Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            $open = $this->openAssignment($vehicle);
            if ($open === null) {
                throw new BusinessRuleException('VEHICLE_NOT_ASSIGNED', "Vehicle {$vehicle->code} has no open assignment.", status: 409);
            }

            $to = $endedAt !== null ? CarbonImmutable::parse($endedAt) : CarbonImmutable::now();
            if (! $to->greaterThan($open->assigned_from)) {
                throw new BusinessRuleException('ASSIGNMENT_OVERLAP', 'An assignment must end after it started.');
            }
            $open->update(['assigned_to' => $to]);

            $this->auditLogger->record('vehicle_unassigned', 'master_data', $vehicle,
                ['sales_representative_id' => $open->sales_representative_id, 'assigned_to' => null],
                ['assigned_to' => $to->toIso8601ZuluString()],
            );

            return $open;
        });
    }

    private function openAssignment(Vehicle $vehicle): ?VehicleAssignment
    {
        return VehicleAssignment::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('assigned_to')
            ->orderByDesc('assigned_from')
            ->first();
    }
}

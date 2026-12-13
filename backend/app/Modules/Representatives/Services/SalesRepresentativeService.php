<?php

namespace App\Modules\Representatives\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for sales representatives.
 *
 * The linked user decides who may sync through the representative's devices
 * (DeviceService::resolveActiveDevice). Changing that link or the branch is therefore audited
 * as "representative_assignment_changed", and a representative who holds a mobile device
 * cannot be left without a user: the device check would then accept any user.
 */
class SalesRepresentativeService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): SalesRepresentative
    {
        return DB::transaction(function () use ($data): SalesRepresentative {
            $data = $this->numbers->withMasterCode($data, 'sales_representative', 'sales_representatives');
            $representative = SalesRepresentative::query()->create($data + ['status' => MasterDataStatus::Active->value])->refresh();
            $this->auditLogger->record('representative_created', 'master_data', $representative, newValues: $representative->only(array_keys($data)));

            return $representative;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SalesRepresentative $representative, array $data): SalesRepresentative
    {
        return DB::transaction(function () use ($representative, $data): SalesRepresentative {
            $representative = SalesRepresentative::query()->whereKey($representative->id)->lockForUpdate()->firstOrFail();
            $representative->fill($data);

            if ($representative->isDirty('user_id') && $representative->user_id === null && $this->holdsDevice($representative)) {
                throw new BusinessRuleException('REPRESENTATIVE_HAS_DEVICE', "Representative {$representative->code} holds a mobile device; link another user instead of removing the user.", status: 409);
            }

            if ($representative->isDirty()) {
                $event = $representative->isDirty(['user_id', 'branch_id']) ? 'representative_assignment_changed' : 'representative_updated';
                $this->auditLogger->recordModelChanges($event, 'master_data', $representative);
                $representative->save();
            }

            return $representative;
        });
    }

    public function setStatus(SalesRepresentative $representative, MasterDataStatus $status): SalesRepresentative
    {
        return DB::transaction(function () use ($representative, $status): SalesRepresentative {
            $representative = SalesRepresentative::query()->whereKey($representative->id)->lockForUpdate()->firstOrFail();
            if ($representative->status === $status->value) {
                return $representative;
            }
            if ($status === MasterDataStatus::Inactive
                && DB::table('vehicle_assignments')->where('sales_representative_id', $representative->id)->whereNull('assigned_to')->exists()) {
                throw new BusinessRuleException('REPRESENTATIVE_HAS_VEHICLE', "Representative {$representative->code} is assigned a vehicle. End the assignment before deactivating.", status: 409);
            }

            $representative->status = $status->value;
            $this->auditLogger->recordModelChanges($status === MasterDataStatus::Active ? 'representative_activated' : 'representative_deactivated', 'master_data', $representative);
            $representative->save();

            return $representative;
        });
    }

    private function holdsDevice(SalesRepresentative $representative): bool
    {
        return DB::table('device_assignments')
            ->where('sales_representative_id', $representative->id)
            ->where(fn ($query) => $query->whereNull('assigned_to')->orWhere('assigned_to', '>', now()))
            ->exists();
    }
}

<?php

namespace App\Modules\MobileSync\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Enums\DeviceStatus;
use App\Modules\MobileSync\Models\DeviceAssignment;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Device lifecycle: a device registers itself (pending), an administrator approves it and
 * assigns it to a sales representative. Only active devices may synchronise.
 */
class DeviceService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array{device_identifier: string, platform: string, model?: string|null, os_version?: string|null, app_version?: string|null}  $data
     */
    public function register(User $user, array $data): MobileDevice
    {
        return DB::transaction(function () use ($user, $data): MobileDevice {
            $device = MobileDevice::query()->firstOrNew(['device_identifier' => $data['device_identifier']]);
            $isNew = ! $device->exists;

            $device->fill([
                'platform' => $data['platform'],
                'model' => $data['model'] ?? null,
                'os_version' => $data['os_version'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'last_seen_at' => now(),
            ]);
            if ($isNew) {
                $device->forceFill(['status' => DeviceStatus::Pending, 'registered_by' => $user->id]);
            }
            $device->save();

            if ($isNew) {
                $this->auditLogger->record('device_registered', 'mobile', $device, newValues: $device->only(['device_identifier', 'platform', 'model']));
            }

            return $device;
        });
    }

    public function approve(MobileDevice $device, ?int $salesRepresentativeId): MobileDevice
    {
        return DB::transaction(function () use ($device, $salesRepresentativeId): MobileDevice {
            $device->forceFill(['status' => DeviceStatus::Active, 'approved_at' => now(), 'approved_by' => Auth::id()])->save();

            if ($salesRepresentativeId !== null) {
                DeviceAssignment::query()->where('mobile_device_id', $device->id)->whereNull('assigned_to')->update(['assigned_to' => now()]);
                DeviceAssignment::query()->create([
                    'mobile_device_id' => $device->id,
                    'sales_representative_id' => $salesRepresentativeId,
                    'assigned_from' => now(),
                    'assigned_by' => Auth::id(),
                ]);
            }

            $this->auditLogger->record('device_approved', 'mobile', $device, newValues: ['sales_representative_id' => $salesRepresentativeId]);

            return $device;
        });
    }

    public function block(MobileDevice $device, string $reason): MobileDevice
    {
        return DB::transaction(function () use ($device, $reason): MobileDevice {
            $device->forceFill(['status' => DeviceStatus::Blocked])->save();
            DB::table('personal_access_tokens')->where('mobile_device_id', $device->id)->delete();
            $this->auditLogger->record('device_blocked', 'mobile', $device, description: $reason);

            return $device;
        });
    }

    /**
     * Returns the approved device. When the device is assigned to a sales representative with a
     * user account, only that user may synchronise through it, so a stolen or shared token
     * cannot post documents under another representative's identity.
     */
    public function resolveActiveDevice(string $deviceIdentifier, ?User $user = null): MobileDevice
    {
        $device = MobileDevice::query()->where('device_identifier', $deviceIdentifier)->first();
        if ($device === null || $device->status !== DeviceStatus::Active) {
            throw new BusinessRuleException('DEVICE_NOT_ACTIVE', 'This device is not registered or not approved for synchronisation.', status: 403);
        }

        if ($user !== null && ($representativeId = $device->currentSalesRepresentativeId()) !== null) {
            $assignedUserId = SalesRepresentative::query()->whereKey($representativeId)->value('user_id');
            if ($assignedUserId !== null && (int) $assignedUserId !== $user->id) {
                throw new BusinessRuleException('DEVICE_NOT_ASSIGNED_TO_USER', 'This device is assigned to another sales representative.', status: 403);
            }
        }

        return $device;
    }
}

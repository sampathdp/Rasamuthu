<?php

namespace App\Modules\MobileSync\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\MobileSync\Enums\DeviceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property DeviceStatus $status
 * @property Carbon|null $approved_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $last_synced_at
 */
class MobileDevice extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => DeviceStatus::class,
            'approved_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return HasMany<DeviceAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(DeviceAssignment::class);
    }

    public function currentSalesRepresentativeId(): ?int
    {
        $id = $this->assignments()
            ->where('assigned_from', '<=', now())
            ->where(fn ($query) => $query->whereNull('assigned_to')->orWhere('assigned_to', '>', now()))
            ->orderByDesc('assigned_from')
            ->value('sales_representative_id');

        return $id !== null ? (int) $id : null;
    }
}

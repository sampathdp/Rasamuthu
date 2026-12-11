<?php

namespace App\Modules\MobileSync\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $received_at
 * @property Carbon|null $completed_at
 */
class SyncBatch extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** @return HasMany<SyncTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(SyncTransaction::class);
    }
}

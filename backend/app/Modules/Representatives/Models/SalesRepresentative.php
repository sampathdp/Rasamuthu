<?php

namespace App\Modules\Representatives\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Identity\Models\User;
use App\Modules\Warehouses\Models\Warehouse;
use Database\Factories\SalesRepresentativeFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $deleted_at
 * @property string $status
 * @property Carbon|null $joined_on
 * @property string $cash_holding_limit
 */
#[UseFactory(SalesRepresentativeFactory::class)]
class SalesRepresentative extends Model
{
    use BelongsToBranch;

    /** @use HasFactory<SalesRepresentativeFactory> */
    use HasFactory, HasPublicUlid, HasUserStamps, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_on' => 'date', 'cash_holding_limit' => 'decimal:2'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The representative's own stock account (warehouse of type "representative"). @return HasOne<Warehouse, $this> */
    public function warehouse(): HasOne
    {
        return $this->hasOne(Warehouse::class);
    }
}

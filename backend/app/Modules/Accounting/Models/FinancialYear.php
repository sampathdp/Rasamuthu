<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\PeriodStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property PeriodStatus $status
 * @property Carbon|null $closed_at
 */
class FinancialYear extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'status' => PeriodStatus::class, 'closed_at' => 'datetime'];
    }

    /** @return HasMany<AccountingPeriod, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(AccountingPeriod::class)->orderBy('period_number');
    }
}

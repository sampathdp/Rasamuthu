<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\JournalSource;
use App\Modules\Accounting\Enums\JournalStatus;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Journal entry header. Only JournalPostingService may create or change entries.
 * Posted entries are immutable (enforced here and by database triggers).
 *
 * @property Carbon $entry_date
 * @property JournalSource $journal_source
 * @property JournalStatus $status
 * @property string $total_debit
 * @property string $total_credit
 * @property string $exchange_rate
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 */
class JournalEntry extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'journal_source' => JournalSource::class,
            'status' => JournalStatus::class,
            'total_debit' => 'decimal:2',
            'total_credit' => 'decimal:2',
            'exchange_rate' => 'decimal:8',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (JournalEntry $entry): void {
            if ($entry->getOriginal('status') !== JournalStatus::Draft && $entry->getOriginal('status') !== JournalStatus::Draft->value) {
                throw new LogicException('Posted journal entries cannot be deleted.');
            }
        });
    }

    /** @return HasMany<JournalEntryLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<AccountingPeriod, $this> */
    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_of_id');
    }

    /** @return HasOne<JournalEntry, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(JournalEntry::class, 'reversal_of_id');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function isDraft(): bool
    {
        return $this->status === JournalStatus::Draft;
    }
}

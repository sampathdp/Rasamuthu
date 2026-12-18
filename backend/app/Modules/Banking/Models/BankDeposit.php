<?php

namespace App\Modules\Banking\Models;

use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * A deposit slip: money or cheques moved from a custody account into a bank account.
 *
 * @property string $deposit_number
 * @property Carbon $deposit_date
 * @property string|null $slip_number
 * @property string $total_amount
 * @property string $status
 * @property string $deposit_type
 */
class BankDeposit extends Model
{
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'bank_deposit';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['deposit_date' => 'date', 'total_amount' => 'decimal:2', 'posted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    /** @return HasMany<BankDepositItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BankDepositItem::class);
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'cash_bank_account_id');
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'from_cash_bank_account_id');
    }
}

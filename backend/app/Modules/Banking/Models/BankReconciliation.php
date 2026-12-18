<?php

namespace App\Modules\Banking\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One bank account reconciled to one bank statement.
 *
 * @property Carbon $statement_date
 * @property string $statement_opening_balance
 * @property string $statement_closing_balance
 * @property string $book_balance
 * @property string $difference
 * @property string $status
 * @property int $cash_bank_account_id
 */
class BankReconciliation extends Model
{
    use HasPublicUlid, HasUserStamps;

    public const DRAFT = 'draft';

    public const COMPLETED = 'completed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'statement_date' => 'date',
            'statement_opening_balance' => 'decimal:2',
            'statement_closing_balance' => 'decimal:2',
            'book_balance' => 'decimal:2',
            'difference' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'cash_bank_account_id');
    }

    /** @return HasMany<BankReconciliationLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankReconciliationLine::class);
    }
}

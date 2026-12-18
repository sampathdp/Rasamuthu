<?php

namespace App\Modules\Banking\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\MasterData\Models\CashBankAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A charge or interest the bank applied that the books did not know about.
 *
 * @property string $transaction_number
 * @property Carbon $transaction_date
 * @property string $transaction_type
 * @property string $amount
 * @property string $status
 */
class BankTransaction extends Model
{
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'bank_transaction';

    public const CHARGE = 'charge';

    public const INTEREST = 'interest';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date', 'amount' => 'decimal:2', 'posted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'cash_bank_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
    }
}

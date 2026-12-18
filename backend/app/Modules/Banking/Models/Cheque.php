<?php

namespace App\Modules\Banking\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Customers\Models\Customer;
use App\Modules\MasterData\Models\Bank;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A cheque in the register. Received cheques move in_hand, deposited, cleared or returned;
 * issued cheques move issued, cleared or cancelled.
 *
 * @property string $direction
 * @property string $cheque_number
 * @property Carbon $cheque_date
 * @property Carbon|null $received_on
 * @property string $amount
 * @property string $status
 * @property Carbon|null $deposited_on
 * @property Carbon|null $cleared_on
 * @property Carbon|null $returned_on
 * @property string|null $return_reason
 */
class Cheque extends Model
{
    use HasPublicUlid, HasUserStamps;

    public const RECEIVED = 'received';

    public const ISSUED = 'issued';

    public const IN_HAND = 'in_hand';

    public const DEPOSITED = 'deposited';

    public const CLEARED = 'cleared';

    public const RETURNED = 'returned';

    public const ISSUED_STATUS = 'issued';

    public const CANCELLED = 'cancelled';

    public const SOURCE_TYPE = 'cheque';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cheque_date' => 'date',
            'received_on' => 'date',
            'amount' => 'decimal:2',
            'deposited_on' => 'date',
            'cleared_on' => 'date',
            'returned_on' => 'date',
        ];
    }

    /** @return BelongsTo<Bank, $this> */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function custodyAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'custody_account_id');
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function depositedToAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'deposited_to_account_id');
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function issuedFromAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class, 'issued_from_account_id');
    }

    /** @return BelongsTo<BankDeposit, $this> */
    public function bankDeposit(): BelongsTo
    {
        return $this->belongsTo(BankDeposit::class);
    }
}

<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cash in hand, petty cash, representative cash float or bank account. Each maps 1:1 to a
 * GL account so the Cash Book / Bank Book is the general ledger of that account.
 *
 * @property bool $is_active
 */
class CashBankAccount extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'gl_account_id');
    }
}

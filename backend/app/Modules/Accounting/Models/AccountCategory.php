<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\NormalBalance;
use Illuminate\Database\Eloquent\Model;

/**
 * @property AccountType $account_type
 * @property NormalBalance $normal_balance
 */
class AccountCategory extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['account_type' => AccountType::class, 'normal_balance' => NormalBalance::class];
    }
}

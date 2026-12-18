<?php

namespace App\Modules\Banking\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A ledger line ticked off in a reconciliation. amount is debit minus credit on the bank account.
 *
 * @property string $amount
 */
class BankReconciliationLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}

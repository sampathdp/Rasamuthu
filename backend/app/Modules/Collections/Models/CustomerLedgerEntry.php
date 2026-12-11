<?php

namespace App\Modules\Collections\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only customer sub-ledger (debit = amount owed by the customer).
 * Its total always equals the Accounts Receivable control account.
 *
 * @property Carbon $entry_date
 * @property string $debit
 * @property string $credit
 */
class CustomerLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'debit' => 'decimal:2', 'credit' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Customer ledger entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Customer ledger entries are immutable.'));
    }
}

<?php

namespace App\Modules\Purchasing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only supplier sub-ledger (credit = amount owed to the supplier).
 * Its total always equals the Accounts Payable control account.
 *
 * @property Carbon $entry_date
 * @property string $debit
 * @property string $credit
 */
class SupplierLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'debit' => 'decimal:2', 'credit' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Supplier ledger entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Supplier ledger entries are immutable.'));
    }
}

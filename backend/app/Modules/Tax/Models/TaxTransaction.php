<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Append-only register of tax charged/claimed on posted documents with the rate applied.
 *
 * @property Carbon $transaction_date
 * @property string $rate_applied
 * @property string $taxable_amount
 * @property string $tax_amount
 */
class TaxTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date', 'rate_applied' => 'decimal:4', 'taxable_amount' => 'decimal:2', 'tax_amount' => 'decimal:2'];
    }
}

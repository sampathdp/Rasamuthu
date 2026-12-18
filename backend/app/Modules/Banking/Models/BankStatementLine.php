<?php

namespace App\Modules\Banking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of an imported bank statement. amount: money in is positive, money out is negative.
 *
 * @property Carbon $line_date
 * @property string $amount
 * @property int|null $journal_entry_line_id
 */
class BankStatementLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['line_date' => 'date', 'amount' => 'decimal:2'];
    }
}

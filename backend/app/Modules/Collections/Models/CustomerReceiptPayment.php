<?php

namespace App\Modules\Collections\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One tender of a receipt (cash, cheque, bank transfer...).
 *
 * @property string $amount
 */
class CustomerReceiptPayment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}

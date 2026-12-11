<?php

namespace App\Modules\Sales\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The exact tax rate applied to an invoice line, preserved for the life of the document.
 *
 * @property string $rate
 * @property string $taxable_amount
 * @property string $tax_amount
 */
class SalesInvoiceItemTax extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:4', 'taxable_amount' => 'decimal:2', 'tax_amount' => 'decimal:2'];
    }
}

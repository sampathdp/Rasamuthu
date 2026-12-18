<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Supplier bill matched to posted GRN lines. Posting moves the value from goods received
 * not invoiced to accounts payable.
 *
 * @property string $invoice_number
 * @property string $supplier_invoice_number
 * @property Carbon $invoice_date
 * @property Carbon $due_date
 * @property string $subtotal
 * @property string $grand_total
 * @property string $amount_paid
 * @property string $amount_credited
 * @property string $balance_due
 * @property PaymentStatus $payment_status
 * @property DocumentStatus $status
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 */
class PurchaseInvoice extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'purchase_invoice';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'amount_credited' => 'decimal:2',
            'balance_due' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
            'status' => DocumentStatus::class,
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<PurchaseInvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceItem::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}

<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Money paid to a supplier, allocated to purchase invoices. Unallocated money stays as an
 * advance on the supplier's account.
 *
 * @property string $payment_number
 * @property Carbon $payment_date
 * @property string $amount
 * @property string $allocated_amount
 * @property string $unallocated_amount
 * @property DocumentStatus $status
 */
class SupplierPayment extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'supplier_payment';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'unallocated_amount' => 'decimal:2',
            'status' => DocumentStatus::class,
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<SupplierPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** @return BelongsTo<CashBankAccount, $this> */
    public function cashBankAccount(): BelongsTo
    {
        return $this->belongsTo(CashBankAccount::class);
    }
}

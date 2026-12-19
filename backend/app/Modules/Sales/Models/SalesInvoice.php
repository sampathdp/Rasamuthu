<?php

namespace App\Modules\Sales\Models;

use App\Modules\Collections\Models\CustomerReceiptAllocation;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Customers\Models\Customer;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\PaymentStatus;
use App\Modules\Sales\Enums\SaleType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Sales invoice. Web and mobile invoices share this table (origin column), so every report
 * filtered by sales representative includes invoices regardless of where they were created.
 *
 * @property string $gross_total
 * @property string $line_discount_total
 * @property string $invoice_discount_amount
 * @property string $net_total
 * @property string $tax_total
 * @property string $rounding_adjustment
 * @property string $grand_total
 * @property string $amount_paid
 * @property string $amount_credited
 * @property string $balance_due
 * @property string $cost_total
 * @property SaleType $sale_type
 * @property DocumentStatus $status
 * @property PaymentStatus $payment_status
 * @property Carbon $invoice_date
 * @property Carbon $due_date
 * @property bool $prices_include_tax
 * @property Carbon|null $posted_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $reversed_at
 * @property string $origin
 * @property string|null $client_reference
 * @property int|null $mobile_device_id
 */
class SalesInvoice extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'sales_invoice';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        $money = array_fill_keys(['gross_total', 'line_discount_total', 'invoice_discount_amount', 'net_total', 'tax_total',
            'rounding_adjustment', 'grand_total', 'amount_paid', 'amount_credited', 'balance_due', 'cost_total'], 'decimal:2');

        return $money + [
            'sale_type' => SaleType::class,
            'status' => DocumentStatus::class,
            'payment_status' => PaymentStatus::class,
            'invoice_date' => 'date',
            'due_date' => 'date',
            'prices_include_tax' => 'boolean',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<SalesInvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class)->orderBy('line_number');
    }

    /** @return HasMany<SalesReturn, $this> */
    public function salesReturns(): HasMany
    {
        return $this->hasMany(SalesReturn::class)->where('status', DocumentStatus::Posted)->orderBy('id');
    }

    /** @return HasMany<CustomerReceiptAllocation, $this> */
    public function receiptAllocations(): HasMany
    {
        return $this->hasMany(CustomerReceiptAllocation::class)->where('status', 'active')->orderBy('id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }
}

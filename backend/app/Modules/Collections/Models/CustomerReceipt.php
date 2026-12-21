<?php

namespace App\Modules\Collections\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Customers\Models\Customer;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Enums\DocumentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $receipt_date
 * @property string $total_amount
 * @property string $allocated_amount
 * @property string $opening_allocated_amount
 * @property string $unallocated_amount
 * @property DocumentStatus $status
 * @property Carbon|null $posted_at
 * @property Carbon|null $reversed_at
 * @property string $origin
 * @property string|null $client_reference
 * @property int|null $mobile_device_id
 */
class CustomerReceipt extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'customer_receipt';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'total_amount' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'opening_allocated_amount' => 'decimal:2',
            'unallocated_amount' => 'decimal:2',
            'status' => DocumentStatus::class,
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return HasMany<CustomerReceiptPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(CustomerReceiptPayment::class)->orderBy('line_number');
    }

    /** @return HasMany<CustomerReceiptAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerReceiptAllocation::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}

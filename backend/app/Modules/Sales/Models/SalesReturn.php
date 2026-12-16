<?php

namespace App\Modules\Sales\Models;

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
 * Goods a customer gave back against a posted invoice. Web and mobile returns share this table
 * (origin column). A return is posted as soon as it is created.
 *
 * @property string $net_total
 * @property string $tax_total
 * @property string $grand_total
 * @property string $cost_total
 * @property DocumentStatus $status
 * @property Carbon $return_date
 * @property string $origin
 * @property string|null $client_reference
 * @property string|null $reason
 */
class SalesReturn extends Model
{
    use BelongsToBranch;
    use HasPublicUlid, HasUserStamps;

    public const SOURCE_TYPE = 'sales_return';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'net_total' => 'decimal:2', 'tax_total' => 'decimal:2', 'grand_total' => 'decimal:2', 'cost_total' => 'decimal:2',
            'status' => DocumentStatus::class,
            'return_date' => 'date',
            'posted_at' => 'datetime',
        ];
    }

    /** @return HasMany<SalesReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class)->orderBy('line_number');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }
}

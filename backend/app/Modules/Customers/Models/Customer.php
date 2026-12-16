<?php

namespace App\Modules\Customers\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Products\Models\PriceList;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRoute;
use App\Modules\Tax\Models\TaxCategory;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $deleted_at
 * @property string $status
 * @property bool $is_credit_allowed
 * @property string $credit_limit
 * @property int $credit_days
 * @property string|null $latitude
 * @property string|null $longitude
 */
#[UseFactory(CustomerFactory::class)]
class Customer extends Model
{
    use BelongsToBranch;

    /** @use HasFactory<CustomerFactory> */
    use HasFactory, HasPublicUlid, HasUserStamps, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_credit_allowed' => 'boolean',
            'credit_limit' => 'decimal:2',
            'credit_days' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<CustomerCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(CustomerCategory::class, 'customer_category_id');
    }

    /** @return BelongsTo<SalesRoute, $this> */
    public function salesRoute(): BelongsTo
    {
        return $this->belongsTo(SalesRoute::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'default_sales_representative_id');
    }

    /** @return BelongsTo<PriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /** @return BelongsTo<PaymentTerm, $this> */
    public function paymentTerm(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class);
    }

    /** @return BelongsTo<TaxCategory, $this> */
    public function taxCategory(): BelongsTo
    {
        return $this->belongsTo(TaxCategory::class);
    }

    /** @return HasMany<CustomerContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class);
    }

    /** @return HasMany<CustomerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }
}

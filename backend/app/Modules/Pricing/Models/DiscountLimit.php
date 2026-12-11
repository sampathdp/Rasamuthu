<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerCategory;
use App\Modules\Products\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A configurable maximum discount. A limit applies to a sales line when every scope it sets
 * (product, customer, customer category) matches and the document date is inside its window.
 * Limits only validate; they never grant a discount.
 *
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property int|null $product_id
 * @property int|null $customer_id
 * @property int|null $customer_category_id
 * @property string|null $max_discount_percent
 * @property string|null $max_discount_amount
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 * @property string|null $notes
 */
class DiscountLimit extends Model
{
    use HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'max_discount_percent' => 'decimal:4',
            'max_discount_amount' => 'decimal:2',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** @return BelongsTo<CustomerCategory, $this> */
    public function customerCategory(): BelongsTo
    {
        return $this->belongsTo(CustomerCategory::class);
    }
}

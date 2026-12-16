<?php

namespace App\Modules\Products\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Core\Models\Concerns\VisibleThroughBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One effective-dated selling price of a product, in one unit, on one price list. The currency
 * and the tax convention (inclusive or exclusive) come from the price list.
 *
 * @property string $ulid
 * @property int $price_list_id
 * @property int $product_id
 * @property int $unit_id
 * @property string $price
 * @property string $minimum_price
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 * @property string|null $notes
 */
class ProductPrice extends Model
{
    use VisibleThroughBranch;

    public function branchParent(): string
    {
        return 'product';
    }

    use HasPublicUlid, HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:4',
            'minimum_price' => 'decimal:4',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<PriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id');
    }
}

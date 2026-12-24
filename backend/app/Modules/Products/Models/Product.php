<?php

namespace App\Modules\Products\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToBranch;
use App\Modules\Core\Models\Concerns\HasPublicUlid;
use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Sales\Models\FreeIssueScheme;
use App\Modules\Tax\Models\TaxCategory;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $status
 * @property Carbon|null $deleted_at
 * @property ProductType $product_type
 * @property bool $is_stock_tracked
 * @property bool $is_batch_tracked
 * @property bool $is_sellable
 * @property bool $is_purchasable
 * @property bool $is_manufactured
 * @property string $reorder_level
 * @property string $reorder_quantity
 * @property string $negative_stock_limit
 * @property string $standard_cost
 * @property string|null $net_weight_grams
 */
#[UseFactory(ProductFactory::class)]
class Product extends Model
{
    use BelongsToBranch;

    public function sharedAcrossBranches(): bool
    {
        return true;
    }

    /** @use HasFactory<ProductFactory> */
    use HasFactory, HasPublicUlid, HasUserStamps, SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'product_type' => ProductType::class,
            'is_stock_tracked' => 'boolean',
            'is_batch_tracked' => 'boolean',
            'is_sellable' => 'boolean',
            'is_purchasable' => 'boolean',
            'is_manufactured' => 'boolean',
            'reorder_level' => 'decimal:4',
            'reorder_quantity' => 'decimal:4',
            'negative_stock_limit' => 'decimal:4',
            'standard_cost' => 'decimal:6',
            'net_weight_grams' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Products of one branch plus the shared ones.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeForBranch(Builder $query, int $branchId): void
    {
        $query->where(fn (Builder $inner) => $inner->whereNull('branch_id')->orWhere('branch_id', $branchId));
    }

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'base_unit_id');
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function salesUnit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'sales_unit_id');
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'purchase_unit_id');
    }

    /** @return HasMany<ProductUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    /** @return HasOne<FreeIssueScheme, $this> */
    public function freeIssueScheme(): HasOne
    {
        return $this->hasOne(FreeIssueScheme::class)->where('is_active', true);
    }

    /** @return BelongsTo<TaxCategory, $this> */
    public function taxCategory(): BelongsTo
    {
        return $this->belongsTo(TaxCategory::class);
    }
}

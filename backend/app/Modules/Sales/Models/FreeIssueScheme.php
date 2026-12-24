<?php

namespace App\Modules\Sales\Models;

use App\Modules\Core\Models\Concerns\HasUserStamps;
use App\Modules\Products\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Buy X of a product, get Y free." Quantities are in each product's base unit. A product
 * has at most one active scheme; a scheme already on an invoice line keeps its terms.
 *
 * @property string $buy_base_quantity
 * @property string $free_base_quantity
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 * @property bool $is_active
 */
class FreeIssueScheme extends Model
{
    use HasUserStamps;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'buy_base_quantity' => 'decimal:4',
            'free_base_quantity' => 'decimal:4',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function freeProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'free_product_id');
    }
}

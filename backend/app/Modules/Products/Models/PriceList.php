<?php

namespace App\Modules\Products\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property string $currency_code
 * @property bool $prices_include_tax
 * @property bool $is_default
 * @property bool $is_active
 */
class PriceList extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['prices_include_tax' => 'boolean', 'is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    /** @return HasMany<ProductPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }
}

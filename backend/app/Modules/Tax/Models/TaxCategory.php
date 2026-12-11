<?php

namespace App\Modules\Tax\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property bool $is_active
 * @property bool $requires_tax_rate when true, a calculation fails if no approved rate is in effect
 */
class TaxCategory extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'requires_tax_rate' => 'boolean'];
    }

    /** @return HasMany<TaxRate, $this> */
    public function rates(): HasMany
    {
        return $this->hasMany(TaxRate::class);
    }
}

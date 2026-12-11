<?php

namespace App\Modules\Core\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property bool $is_active
 * @property int $financial_year_start_month
 */
class Company extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'financial_year_start_month' => 'integer'];
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /**
     * The ERP runs for a single legal entity (see ADR-0003).
     */
    public static function current(): self
    {
        return static::query()->where('is_active', true)->orderBy('id')->firstOrFail();
    }
}

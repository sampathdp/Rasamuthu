<?php

namespace App\Modules\Products\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $ulid
 * @property string $ratio_to_category_base
 * @property bool $is_category_base
 * @property bool $is_active
 */
class UnitOfMeasure extends Model
{
    use HasPublicUlid;

    protected $table = 'units_of_measure';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ratio_to_category_base' => 'decimal:8', 'is_category_base' => 'boolean', 'is_active' => 'boolean'];
    }
}

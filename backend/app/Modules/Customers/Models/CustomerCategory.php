<?php

namespace App\Modules\Customers\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $ulid
 * @property bool $is_active
 */
class CustomerCategory extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

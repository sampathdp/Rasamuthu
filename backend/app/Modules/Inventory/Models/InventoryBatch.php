<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $manufactured_on
 * @property Carbon|null $expires_on
 */
class InventoryBatch extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['manufactured_on' => 'date', 'expires_on' => 'date'];
    }
}

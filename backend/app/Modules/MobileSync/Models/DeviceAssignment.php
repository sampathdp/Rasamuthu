<?php

namespace App\Modules\MobileSync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $assigned_from
 * @property Carbon|null $assigned_to
 */
class DeviceAssignment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['assigned_from' => 'datetime', 'assigned_to' => 'datetime'];
    }
}

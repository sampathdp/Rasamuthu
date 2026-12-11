<?php

namespace App\Modules\GPS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $latitude
 * @property string $longitude
 * @property string|null $accuracy_meters
 * @property string|null $speed_mps
 * @property Carbon $recorded_at
 * @property Carbon $received_at
 */
class GpsLocation extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'accuracy_meters' => 'decimal:2',
            'speed_mps' => 'decimal:2',
            'recorded_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }
}

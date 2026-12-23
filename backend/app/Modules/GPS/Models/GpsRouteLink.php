<?php

namespace App\Modules\GPS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Estimated road route between two consecutive recorded points.
 *
 * @property int $sales_representative_id
 * @property Carbon $started_at
 * @property Carbon $ended_at
 * @property string $provider
 * @property int|null $distance_meters
 * @property string|null $reason
 * @property list<array{0: float, 1: float}>|null $geometry
 */
class GpsRouteLink extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'routed_at' => 'datetime',
            'geometry' => 'array',
        ];
    }
}

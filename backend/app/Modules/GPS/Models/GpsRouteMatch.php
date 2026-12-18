<?php

namespace App\Modules\GPS\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $sales_representative_id
 * @property Carbon $started_at
 * @property Carbon $ended_at
 * @property int $point_count
 * @property int $matched_point_count
 * @property string $status matched|unmatched
 * @property string $provider
 * @property string|null $confidence
 * @property string|null $reason
 * @property list<list<array{0: float, 1: float}>>|null $geometry
 */
class GpsRouteMatch extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'matched_at' => 'datetime',
            'geometry' => 'array',
        ];
    }
}

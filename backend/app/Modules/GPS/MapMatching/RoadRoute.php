<?php

namespace App\Modules\GPS\MapMatching;

final class RoadRoute
{
    /**
     * @param  list<array{0: float, 1: float}>  $line  road-following polyline as [lat, lng]
     */
    public function __construct(
        public readonly array $line,
        public readonly float $distanceMeters,
    ) {}
}

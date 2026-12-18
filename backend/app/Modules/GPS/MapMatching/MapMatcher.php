<?php

namespace App\Modules\GPS\MapMatching;

/**
 * Snaps a short run of consecutive GPS points to the road network. Implementations must never
 * invent a route: parts they cannot match are left out of the result.
 */
interface MapMatcher
{
    public function name(): string;

    /**
     * @param  list<array{lat: float, lng: float, accuracy: float|null, timestamp: int}>  $points  ascending, strictly increasing timestamps
     *
     * @throws MapMatchingUnavailable when the provider cannot be reached or answers with an error
     */
    public function match(array $points): MatchedPath;
}

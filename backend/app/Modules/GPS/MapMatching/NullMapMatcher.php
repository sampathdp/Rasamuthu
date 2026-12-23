<?php

namespace App\Modules\GPS\MapMatching;

/**
 * Used when no provider is configured: nothing is matched and viewers fall back to raw GPS.
 */
class NullMapMatcher implements MapMatcher
{
    public function name(): string
    {
        return 'none';
    }

    public function match(array $points): MatchedPath
    {
        throw new MapMatchingUnavailable('No map-matching provider is configured.');
    }

    public function route(array $from, array $to): ?RoadRoute
    {
        throw new MapMatchingUnavailable('No map-matching provider is configured.');
    }
}

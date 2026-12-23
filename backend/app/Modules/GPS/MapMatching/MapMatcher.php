<?php

namespace App\Modules\GPS\MapMatching;

/**
 * Road network lookups. match() snaps a short run of consecutive GPS points to roads and must
 * leave out parts it cannot match. route() gives the likely road route between two positions; its
 * result is an estimate and is stored and shown as such.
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

    /**
     * Road route between two positions, or null when there is none.
     *
     * @param  array{lat: float, lng: float}  $from
     * @param  array{lat: float, lng: float}  $to
     *
     * @throws MapMatchingUnavailable when the provider cannot be reached or answers with an error
     */
    public function route(array $from, array $to): ?RoadRoute;
}

<?php

namespace App\Modules\GPS\MapMatching;

/**
 * @phpstan-type Polyline list<array{0: float, 1: float}>
 */
final class MatchedPath
{
    /**
     * @param  list<list<array{0: float, 1: float}>>  $parts  road-following polylines as [lat, lng]; several when the provider split the trace
     * @param  float|null  $confidence  lowest confidence of the parts, 0..1
     * @param  int  $matchedPoints  input points the provider placed on a road
     */
    public function __construct(
        public readonly array $parts,
        public readonly ?float $confidence,
        public readonly int $matchedPoints,
    ) {}

    public static function none(): self
    {
        return new self([], null, 0);
    }
}

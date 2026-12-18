<?php

namespace App\Modules\GPS\MapMatching;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * OSRM "match" service (self-hosted, https://project-osrm.org). GPS points are sent to the
 * configured base_url only; use a server operated by the business, not a public demo server.
 */
class OsrmMapMatcher implements MapMatcher
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $profile = 'driving',
        private readonly int $timeoutSeconds = 10,
        private readonly float $minRadius = 5.0,
        private readonly float $maxRadius = 50.0,
    ) {}

    public function name(): string
    {
        return 'osrm';
    }

    public function match(array $points): MatchedPath
    {
        $coordinates = implode(';', array_map(fn (array $p): string => $this->fmt($p['lng']).','.$this->fmt($p['lat']), $points));
        $radiuses = implode(';', array_map(fn (array $p): string => $this->fmt(min($this->maxRadius, max($this->minRadius, ($p['accuracy'] ?? 15.0)))), $points));
        $timestamps = implode(';', array_map(fn (array $p): int => $p['timestamp'], $points));

        try {
            $response = Http::timeout($this->timeoutSeconds)->acceptJson()->get(
                rtrim($this->baseUrl, '/')."/match/v1/{$this->profile}/{$coordinates}",
                ['geometries' => 'geojson', 'overview' => 'full', 'gaps' => 'split', 'tidy' => 'true', 'radiuses' => $radiuses, 'timestamps' => $timestamps],
            );
        } catch (ConnectionException $e) {
            throw new MapMatchingUnavailable('Map-matching server unreachable.', 0, $e);
        }

        $body = $response->json();
        // NoMatch / NoSegment are valid answers: the trace is not on the known road network.
        if (is_array($body) && in_array($body['code'] ?? null, ['NoMatch', 'NoSegment'], true)) {
            return MatchedPath::none();
        }
        if (! $response->successful() || ! is_array($body) || ($body['code'] ?? null) !== 'Ok') {
            throw new MapMatchingUnavailable('Map-matching server error (HTTP '.$response->status().').');
        }

        $parts = [];
        $confidence = null;
        foreach ($body['matchings'] ?? [] as $matching) {
            $line = array_map(fn (array $c): array => [(float) $c[1], (float) $c[0]], $matching['geometry']['coordinates'] ?? []);
            if (count($line) < 2) {
                continue;
            }
            $parts[] = $line;
            $c = (float) ($matching['confidence'] ?? 0.0);
            $confidence = $confidence === null ? $c : min($confidence, $c);
        }
        $matched = count(array_filter($body['tracepoints'] ?? [], fn ($t): bool => $t !== null));

        return new MatchedPath($parts, $confidence, $matched);
    }

    private function fmt(float $value): string
    {
        return rtrim(rtrim(number_format($value, 7, '.', ''), '0'), '.');
    }
}

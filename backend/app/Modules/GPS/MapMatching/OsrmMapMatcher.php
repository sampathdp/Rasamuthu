<?php

namespace App\Modules\GPS\MapMatching;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * OSRM "match" and "route" services (self-hosted, https://project-osrm.org). GPS points are sent to the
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
        private readonly float $routeSnapRadius = 200.0,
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

        // NoMatch / NoSegment are valid answers: the trace is not on the known road network.
        $body = $this->request('match', $coordinates, ['gaps' => 'split', 'tidy' => 'true', 'radiuses' => $radiuses, 'timestamps' => $timestamps], ['NoMatch', 'NoSegment']);
        if ($body === null) {
            return MatchedPath::none();
        }

        $parts = [];
        $confidence = null;
        foreach ($body['matchings'] ?? [] as $matching) {
            $line = $this->line($matching);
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

    public function route(array $from, array $to): ?RoadRoute
    {
        $coordinates = implode(';', array_map(fn (array $p): string => $this->fmt($p['lng']).','.$this->fmt($p['lat']), [$from, $to]));
        $radius = $this->fmt($this->routeSnapRadius);

        $body = $this->request('route', $coordinates, ['alternatives' => 'false', 'radiuses' => "{$radius};{$radius}"], ['NoRoute', 'NoSegment']);
        $route = $body['routes'][0] ?? null;
        if ($route === null) {
            return null;
        }
        $line = $this->line($route);

        return count($line) < 2 ? null : new RoadRoute($line, (float) ($route['distance'] ?? 0.0));
    }

    /**
     * @param  array<string, string>  $query
     * @param  list<string>  $emptyCodes  OSRM codes that mean "nothing found" rather than a failure
     * @return array<string, mixed>|null null when nothing was found
     */
    private function request(string $service, string $coordinates, array $query, array $emptyCodes): ?array
    {
        try {
            $response = Http::timeout($this->timeoutSeconds)->acceptJson()->get(
                rtrim($this->baseUrl, '/')."/{$service}/v1/{$this->profile}/{$coordinates}",
                ['geometries' => 'geojson', 'overview' => 'full'] + $query,
            );
        } catch (ConnectionException $e) {
            throw new MapMatchingUnavailable('Map-matching server unreachable.', 0, $e);
        }

        $body = $response->json();
        if (is_array($body) && in_array($body['code'] ?? null, $emptyCodes, true)) {
            return null;
        }
        if (! $response->successful() || ! is_array($body) || ($body['code'] ?? null) !== 'Ok') {
            throw new MapMatchingUnavailable('Map-matching server error (HTTP '.$response->status().').');
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $item  an OSRM matching or route with GeoJSON geometry
     * @return list<array{0: float, 1: float}>
     */
    private function line(array $item): array
    {
        return array_map(fn (array $c): array => [(float) $c[1], (float) $c[0]], $item['geometry']['coordinates'] ?? []);
    }

    private function fmt(float $value): string
    {
        return rtrim(rtrim(number_format($value, 7, '.', ''), '0'), '.');
    }
}

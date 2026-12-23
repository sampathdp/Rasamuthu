<?php

namespace App\Modules\GPS\Console;

use App\Modules\GPS\MapMatching\MapMatcher;
use App\Modules\GPS\Services\GpsRouteMatchingService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class MatchGpsRoutesCommand extends Command
{
    protected $signature = 'erp:gps-match-routes {--days=2 : Look back this many days} {--representative= : Internal representative id}';

    protected $description = 'Road-match recorded GPS points (derived geometry only; raw points are never changed)';

    public function handle(GpsRouteMatchingService $service, MapMatcher $matcher): int
    {
        if ($matcher->name() === 'none') {
            $this->components->info('No map-matching provider configured (ERP_GPS_MATCH_PROVIDER); nothing to do.');

            return self::SUCCESS;
        }

        $result = $service->run(
            CarbonImmutable::now('UTC')->subDays(max(1, (int) $this->option('days'))),
            $this->option('representative') === null ? null : (int) $this->option('representative'),
        );

        $this->table(['Matched', 'Unmatched', 'Stale removed', 'Gap routes', 'Provider unavailable'], [[$result['matched'], $result['unmatched'], $result['stale_removed'], $result['links'], $result['provider_unavailable'] ? 'yes' : 'no']]);
        if ($result['provider_unavailable']) {
            Log::warning('gps.map_matching_unavailable', $result);
        }

        return self::SUCCESS;
    }
}

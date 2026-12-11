<?php

namespace App\Modules\Core\Support;

use Carbon\CarbonImmutable;

/**
 * Timestamps are stored in UTC; business dates (invoice date, posting date) follow the
 * company's local calendar (Asia/Colombo by default).
 */
final class BusinessClock
{
    public static function timezone(): string
    {
        return (string) config('erp.business_timezone', 'Asia/Colombo');
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    public static function todayString(): string
    {
        return self::today()->toDateString();
    }
}

<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Core\Support\Decimal;

/** Money and quantities leave the API as decimal strings, like everywhere else in it. */
final class Value
{
    public static function format(string $type, mixed $value): string|int
    {
        return match ($type) {
            'money' => (string) Decimal::money((string) $value),
            'qty' => (string) Decimal::quantity((string) $value),
            'percent' => number_format((float) $value, 2, '.', ''),
            'int' => (int) $value,
            default => (string) $value,
        };
    }
}

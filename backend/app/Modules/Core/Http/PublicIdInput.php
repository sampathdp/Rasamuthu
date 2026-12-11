<?php

namespace App\Modules\Core\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Transition helper for the older v1 endpoints that take internal integer ids (ADR-0002,
 * "accept both forms in v1"). A 26-character ULID in one of the mapped inputs is replaced
 * with the internal id before validation, so the existing integer rules keep working. An
 * unknown ULID is left unchanged and fails the endpoint's own "integer" rule.
 */
final class PublicIdInput
{
    /**
     * @param  array<string, string>  $map  input key (may contain one "*" for list items) => table
     */
    public static function toInternalIds(Request $request, array $map): void
    {
        $input = $request->all();

        foreach ($map as $key => $table) {
            if (! str_contains($key, '.*.')) {
                if (self::isUlid($input[$key] ?? null)) {
                    $input[$key] = self::internalId($table, $input[$key]) ?? $input[$key];
                }

                continue;
            }

            [$listKey, $field] = explode('.*.', $key, 2);
            $list = Arr::get($input, $listKey);
            if (! is_array($list)) {
                continue;
            }

            foreach ($list as $index => $row) {
                if (is_array($row) && self::isUlid($row[$field] ?? null)) {
                    $list[$index][$field] = self::internalId($table, $row[$field]) ?? $row[$field];
                }
            }
            Arr::set($input, $listKey, $list);
        }

        $request->replace($input);
    }

    private static function isUlid(mixed $value): bool
    {
        return is_string($value) && strlen($value) === 26 && ! ctype_digit($value);
    }

    private static function internalId(string $table, string $ulid): ?int
    {
        $id = DB::table($table)->where('ulid', $ulid)->value('id');

        return $id === null ? null : (int) $id;
    }
}

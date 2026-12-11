<?php

namespace App\Modules\Core\Http\Requests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Form requests accept public ULIDs for referenced records ("category_id": "01J…") and
 * hand services the internal BIGINT keys under the real column name, so internal ids
 * never travel through the API.
 */
trait ResolvesPublicIds
{
    /** @var array<string, bool> table => has a deleted_at column (schema lookups are cached per process) */
    private static array $softDeletingTables = [];

    /**
     * Rules for "the value is the ULID of a usable row": not archived and, when an activity
     * column is given, active ("status" = active, or the boolean column = true).
     *
     * @return list<mixed>
     */
    protected function publicIdRule(string $table, ?string $activeColumn = null): array
    {
        $exists = Rule::exists($table, 'ulid');
        if (self::$softDeletingTables[$table] ??= Schema::hasColumn($table, 'deleted_at')) {
            $exists = $exists->whereNull('deleted_at');
        }
        if ($activeColumn === 'status') {
            $exists = $exists->where('status', 'active');
        } elseif ($activeColumn !== null) {
            $exists = $exists->where($activeColumn, true);
        }

        return ['string', 'size:26', $exists];
    }

    /**
     * Replaces ULID inputs with internal ids.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array{0: string, 1: string}>  $map  input key => [table, column]
     * @return array<string, mixed>
     */
    protected function resolvePublicIds(array $data, array $map): array
    {
        foreach ($map as $inputKey => [$table, $column]) {
            if (! array_key_exists($inputKey, $data)) {
                continue;
            }
            $value = $data[$inputKey];
            unset($data[$inputKey]);
            $data[$column] = $value === null ? null : (int) DB::table($table)->where('ulid', $value)->value('id');
        }

        return $data;
    }
}

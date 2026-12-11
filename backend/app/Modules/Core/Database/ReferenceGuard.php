<?php

namespace App\Modules\Core\Database;

use Illuminate\Support\Facades\DB;

/**
 * Answers "is this row used anywhere?" before master data is archived or deleted.
 *
 * Soft deletes bypass foreign keys, so the check is done in the application. The list of
 * referencing columns is read from information_schema, so tables added later are covered
 * automatically. Foreign keys declared ON DELETE CASCADE point at rows the parent owns
 * (contacts, addresses, alternative units) and are not treated as usage.
 */
class ReferenceGuard
{
    /** @var array<string, list<array{table: string, column: string}>> */
    private array $columns = [];

    /**
     * @return list<array{table: string, column: string}>
     */
    public function referencingColumns(string $table): array
    {
        return $this->columns[$table] ??= array_values(array_map(
            fn (object $row): array => ['table' => (string) $row->table_name, 'column' => (string) $row->column_name],
            DB::select(
                'SELECT k.TABLE_NAME AS table_name, k.COLUMN_NAME AS column_name
                   FROM information_schema.KEY_COLUMN_USAGE k
                   JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                     ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                  WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE()
                    AND k.REFERENCED_TABLE_NAME = ?
                    AND k.REFERENCED_COLUMN_NAME = ?
                    AND r.DELETE_RULE <> ?
                  ORDER BY k.TABLE_NAME, k.COLUMN_NAME',
                [$table, 'id', 'CASCADE'],
            ),
        ));
    }

    /**
     * Returns the names of the tables that hold at least one row referencing $id.
     *
     * @param  list<string>  $ignoreTables  tables whose references do not count as usage
     * @return list<string>
     */
    public function usages(string $table, int $id, array $ignoreTables = []): array
    {
        $usedIn = [];
        foreach ($this->referencingColumns($table) as $reference) {
            if (in_array($reference['table'], $ignoreTables, true) || in_array($reference['table'], $usedIn, true)) {
                continue;
            }
            if (DB::table($reference['table'])->where($reference['column'], $id)->exists()) {
                $usedIn[] = $reference['table'];
            }
        }

        return $usedIn;
    }

    /**
     * @param  list<string>  $ignoreTables
     */
    public function isReferenced(string $table, int $id, array $ignoreTables = []): bool
    {
        return $this->usages($table, $id, $ignoreTables) !== [];
    }
}

<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shared plumbing for importing master data from spreadsheet rows (Excel or CSV, parsed by
 * the client into one object per row keyed by column header).
 *
 * An import is all or nothing: every row runs inside one transaction, every failing row is
 * collected, and if any row failed nothing is written and IMPORT_FAILED lists the row errors.
 * Fixing the file and importing it again is therefore always safe.
 *
 * References are given by their business code (branch_code, category_code …), never by id.
 */
class SpreadsheetImporter
{
    public const MAX_ROWS = 1000;

    /** @var array<string, array<string, int|null>> table => code => id */
    private array $ids = [];

    /** @var array<string, bool> */
    private array $softDeleting = [];

    /**
     * Header keys become snake_case ("Branch Code" => branch_code), numbers become strings
     * (so length rules count characters) and empty cells become null.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalize(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $key))), '_');
            if ($key === '') {
                continue;
            }
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }
            if (is_string($value)) {
                $value = trim($value);
            }
            $out[$key] = $value === '' ? null : $value;
        }

        return $out;
    }

    /**
     * Rule for "the value is the code of a usable row" (not archived, active).
     */
    public function codeRule(string $table, ?string $activeColumn = null): Exists
    {
        $rule = Rule::exists($table, 'code');
        if ($this->softDeleting[$table] ??= Schema::hasColumn($table, 'deleted_at')) {
            $rule = $rule->whereNull('deleted_at');
        }
        if ($activeColumn === 'status') {
            return $rule->where('status', 'active');
        }

        return $activeColumn !== null ? $rule->where($activeColumn, true) : $rule;
    }

    public function idForCode(string $table, mixed $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }
        $code = (string) $code;
        if (! array_key_exists($code, $this->ids[$table] ?? [])) {
            $id = DB::table($table)->where('code', $code)->value('id');
            $this->ids[$table][$code] = $id === null ? null : (int) $id;
        }

        return $this->ids[$table][$code];
    }

    /**
     * Spreadsheet booleans: yes/no, y/n, true/false, 1/0, active/inactive. Null stays null.
     */
    public function boolean(mixed $value): ?bool
    {
        if ($value === null || is_bool($value)) {
            return $value;
        }

        return match (strtolower(trim((string) $value))) {
            'yes', 'y', 'true', '1', 'active' => true,
            'no', 'n', 'false', '0', 'inactive' => false,
            default => null,
        };
    }

    /**
     * Validates one row; throws ValidationException with the row's field errors.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function validate(array $row, array $rules): array
    {
        return Validator::make($row, $rules)->validate();
    }

    /**
     * Runs $importRow for every row in one transaction.
     *
     * @param  list<array<array-key, mixed>>  $rows
     * @param  callable(array<string, mixed>): string  $importRow  returns "created" or "updated"
     * @return array{total: int, created: int, updated: int}
     */
    public function run(array $rows, callable $importRow, int $firstRowNumber = 2): array
    {
        $counts = ['total' => count($rows), 'created' => 0, 'updated' => 0];
        $failures = [];

        DB::beginTransaction();
        try {
            foreach ($rows as $index => $row) {
                $rowNumber = $index + $firstRowNumber;
                try {
                    $outcome = DB::transaction(fn (): string => $importRow($this->normalize($row)));
                    $counts[$outcome]++;
                } catch (ValidationException $e) {
                    $failures[] = ['row' => $rowNumber, 'errors' => array_merge(...array_values($e->errors()))];
                } catch (BusinessRuleException $e) {
                    $failures[] = ['row' => $rowNumber, 'errors' => [$e->getMessage()]];
                }
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if ($failures !== []) {
            DB::rollBack();
            $count = count($failures);
            throw new BusinessRuleException('IMPORT_FAILED', "{$count} of {$counts['total']} rows have errors. Nothing was imported; fix the rows and import the file again.", ['rows' => $failures]);
        }

        DB::commit();

        return $counts;
    }
}

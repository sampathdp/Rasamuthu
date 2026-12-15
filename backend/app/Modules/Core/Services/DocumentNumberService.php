<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\DocumentSequence;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Concurrency-safe document numbering.
 *
 * The sequence row is locked with SELECT ... FOR UPDATE inside the caller's transaction, so
 * two concurrent requests can never receive the same number, and a rolled-back document
 * releases its number together with the rest of the transaction. The unique index on each
 * document's number column is the final safety net.
 */
class DocumentNumberService
{
    public function next(string $documentType, CarbonInterface|string $documentDate, ?int $branchId = null): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Document numbers must be allocated inside a database transaction.');
        }

        $config = config("erp.document_numbers.{$documentType}");
        if (! is_array($config)) {
            throw new BusinessRuleException('UNKNOWN_DOCUMENT_TYPE', "No numbering rule is configured for [{$documentType}].");
        }

        $year = (int) substr($documentDate instanceof CarbonInterface ? $documentDate->toDateString() : $documentDate, 0, 4);
        $branchCode = null;
        $scopeKey = "Y{$year}";

        if (($config['per_branch'] ?? false) === true) {
            if ($branchId === null) {
                throw new BusinessRuleException('BRANCH_REQUIRED', "Numbering for [{$documentType}] is per branch; a branch is required.");
            }
            $branchCode = Branch::query()->whereKey($branchId)->value('code');
            $scopeKey .= ":B{$branchId}";
        }

        $sequence = $this->lockSequence($documentType, $scopeKey, $config, $branchCode !== null ? $branchId : null);

        $number = $sequence->next_number;
        $sequence->next_number = $number + 1;
        $sequence->save();

        $parts = array_filter([$sequence->prefix, $branchCode, (string) $year]);

        return implode('-', $parts).'-'.str_pad((string) $number, $sequence->padding, '0', STR_PAD_LEFT);
    }

    /**
     * Reserves $size consecutive numbers of a yearly sequence that is kept separately for each
     * $scope (for example one representative), and returns the first one. Call inside the
     * caller's transaction; the row stays locked until it ends, so no number is handed out twice.
     *
     * @return array{start: int, padding: int}
     */
    public function reserveBlock(string $documentType, CarbonInterface|string $documentDate, string $prefix, int $size, string $scope): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Document numbers must be allocated inside a database transaction.');
        }

        $year = (int) substr($documentDate instanceof CarbonInterface ? $documentDate->toDateString() : $documentDate, 0, 4);
        $sequence = $this->lockSequence($documentType, "Y{$year}:{$scope}", ['prefix' => $prefix, 'padding' => 6], null);

        $start = (int) $sequence->next_number;
        $sequence->next_number = $start + $size;
        $sequence->save();

        return ['start' => $start, 'padding' => (int) $sequence->padding];
    }

    /**
     * Next master-data code such as CUS-00001: one sequence that never resets, under the same
     * row lock as document numbers. Codes for which $isTaken returns true (entered by hand)
     * are skipped.
     *
     * @param  Closure(string): bool  $isTaken
     */
    public function nextMasterCode(string $codeType, Closure $isTaken): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Master codes must be allocated inside a database transaction.');
        }

        $config = config("erp.master_codes.{$codeType}");
        if (! is_array($config)) {
            throw new BusinessRuleException('UNKNOWN_CODE_TYPE', "No code rule is configured for [{$codeType}].");
        }

        $sequence = $this->lockSequence("code:{$codeType}", 'ALL', $config, null);

        do {
            $code = $sequence->prefix.'-'.str_pad((string) $sequence->next_number, $sequence->padding, '0', STR_PAD_LEFT);
            $sequence->next_number++;
        } while ($isTaken($code));

        $sequence->save();

        return $code;
    }

    /**
     * Fills an empty or missing "code" in a new record's data with the next master code for
     * $codeType, skipping codes already used in $table. Call inside the create transaction.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function withMasterCode(array $data, string $codeType, string $table): array
    {
        if (is_string($data['code'] ?? null) && trim($data['code']) !== '') {
            return $data;
        }

        $data['code'] = $this->nextMasterCode($codeType, fn (string $code): bool => DB::table($table)->where('code', $code)->exists());

        return $data;
    }

    /**
     * Locks the sequence row for the rest of the caller's transaction.
     *
     * A missing row (first document of a year or branch) is created through a separate
     * autocommit connection before locking. Creating it inside the caller's transaction would
     * let two first documents deadlock on the unique index gap; committed independently, the
     * row is visible to the locking read and concurrent creators are absorbed by INSERT IGNORE.
     *
     * Existence is also checked on the autocommit connection. The caller's plain read uses the
     * transaction's REPEATABLE READ snapshot, which cannot see a row the autocommit connection
     * created after that snapshot (for example the second journal entry of the first invoice of
     * a year). INSERT IGNORE of such a row would wait for the shared lock on the row this same
     * transaction already holds FOR UPDATE, blocking until innodb_lock_wait_timeout.
     *
     * @param  array{prefix: string, padding?: int}  $config
     */
    private function lockSequence(string $documentType, string $scopeKey, array $config, ?int $branchId): DocumentSequence
    {
        $exists = DocumentSequence::query()
            ->where('document_type', $documentType)
            ->where('scope_key', $scopeKey)
            ->exists()
            || $this->autocommitConnection()->table('document_sequences')
                ->where('document_type', $documentType)
                ->where('scope_key', $scopeKey)
                ->exists();

        if (! $exists) {
            $this->autocommitConnection()->table('document_sequences')->insertOrIgnore([
                'document_type' => $documentType,
                'scope_key' => $scopeKey,
                'branch_id' => $branchId,
                'prefix' => $config['prefix'],
                'next_number' => 1,
                'padding' => $config['padding'] ?? 6,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return DocumentSequence::query()
            ->where('document_type', $documentType)
            ->where('scope_key', $scopeKey)
            ->lockForUpdate()
            ->first() ?? throw new LogicException('Document sequence could not be initialised.');
    }

    private function autocommitConnection(): ConnectionInterface
    {
        $default = (string) config('database.default');
        $name = $default.'_document_sequences';

        if (config("database.connections.{$name}") === null) {
            config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        }

        return DB::connection($name);
    }
}

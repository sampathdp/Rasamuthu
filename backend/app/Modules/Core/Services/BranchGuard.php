<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the books and stock of each branch separate: a record may only be used by documents
 * of its own branch. Records without a branch are shared.
 */
class BranchGuard
{
    /**
     * @param  array<string, iterable<int|string|null>>  $references  table => record ids
     */
    public function assertSameBranch(int $branchId, array $references): void
    {
        foreach ($references as $table => $ids) {
            $ids = array_values(array_unique(array_filter([...$ids])));
            if ($ids === []) {
                continue;
            }

            $foreign = DB::table($table)->whereIn('id', $ids)
                ->whereNotNull('branch_id')->where('branch_id', '!=', $branchId)
                ->value('id');
            if ($foreign !== null) {
                $label = str_replace('_', ' ', $table);

                throw new BusinessRuleException('BRANCH_MISMATCH', "A record from {$label} belongs to another branch.", ['table' => $table]);
            }
        }
    }
}

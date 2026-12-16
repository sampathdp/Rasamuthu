<?php

namespace App\Modules\Core\Models\Concerns;

use App\Modules\Core\Support\BranchAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * For records that have no branch of their own: a branch-locked user sees them only when the
 * parent named by branchParent() is visible to them.
 */
trait VisibleThroughBranch
{
    public static function bootVisibleThroughBranch(): void
    {
        static::addGlobalScope('branch', function (Builder $query): void {
            if (BranchAccess::lockedBranchId() !== null) {
                $query->whereHas($query->getModel()->branchParent());
            }
        });
    }

    abstract public function branchParent(): string;
}

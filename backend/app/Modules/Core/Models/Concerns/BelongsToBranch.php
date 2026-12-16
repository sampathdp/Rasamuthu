<?php

namespace App\Modules\Core\Models\Concerns;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\BranchAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Hides other branches' records from a branch-locked user and stops them writing outside
 * their branch. Query builder statements bypass this and must filter by BranchAccess.
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch', function (Builder $query): void {
            $branchId = BranchAccess::lockedBranchId();
            if ($branchId !== null) {
                $model = $query->getModel();
                $query->where(function (Builder $inner) use ($model, $branchId): void {
                    $inner->where($model->qualifyColumn($model->branchColumn()), $branchId);
                    if ($model->sharedAcrossBranches()) {
                        $inner->orWhereNull($model->qualifyColumn($model->branchColumn()));
                    }
                });
            }
        });

        static::creating(function (Model $model): void {
            $branchId = BranchAccess::lockedBranchId();
            if ($branchId !== null && $model->getAttribute($model->branchColumn()) === null) {
                $model->setAttribute($model->branchColumn(), $branchId);
            }
        });

        $guard = function (Model $model): void {
            $branchId = BranchAccess::lockedBranchId();
            $column = $model->branchColumn();
            if ($branchId === null) {
                return;
            }
            $previous = $model->exists ? $model->getOriginal($column) : $branchId;
            $next = $model->exists ? $model->getAttribute($column) : ($model->getAttribute($column) ?? $branchId);
            if ((int) $previous !== $branchId || (int) $next !== $branchId) {
                throw new BusinessRuleException('BRANCH_FORBIDDEN', 'You may only change records of your own branch.', status: 403);
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    public function branchColumn(): string
    {
        return 'branch_id';
    }

    /** Whether records without a branch are visible to every branch. */
    public function sharedAcrossBranches(): bool
    {
        return false;
    }
}

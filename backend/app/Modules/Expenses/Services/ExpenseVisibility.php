<?php

namespace App\Modules\Expenses\Services;

use App\Modules\Expenses\Models\Expense;
use App\Modules\Identity\Models\User;
use App\Modules\Representatives\Models\SalesRepresentative;

/**
 * Row-level scope for expenses, the same rule sales invoices use: without "expenses.view_all"
 * a user only reaches expenses of the representative linked to their own user. A user with no
 * linked representative reaches none.
 */
class ExpenseVisibility
{
    /**
     * Null when the user may see every expense, otherwise the representative id they are
     * limited to (0 when they have no representative).
     */
    public function restrictedRepresentativeId(User $user): ?int
    {
        if ($user->hasPermission('expenses.view_all')) {
            return null;
        }

        return (int) (SalesRepresentative::query()->where('user_id', $user->id)->value('id') ?? 0);
    }

    public function canSee(User $user, Expense $expense): bool
    {
        $representativeId = $this->restrictedRepresentativeId($user);

        return $representativeId === null
            || ($representativeId !== 0 && (int) $expense->sales_representative_id === $representativeId);
    }
}

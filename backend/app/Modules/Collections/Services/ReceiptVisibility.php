<?php

namespace App\Modules\Collections\Services;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Identity\Models\User;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * Row-level scope for customer receipts, the same rule sales invoices use: without
 * "collections.receipts.view_all" a user only reaches receipts of the representative linked to
 * their own user. A user with no linked representative reaches none.
 */
class ReceiptVisibility
{
    /**
     * Null when the user may see every receipt, otherwise the representative id they are
     * limited to (0 when they have no representative).
     */
    public function restrictedRepresentativeId(User $user): ?int
    {
        if ($user->hasPermission('collections.receipts.view_all')) {
            return null;
        }

        return (int) (SalesRepresentative::query()->where('user_id', $user->id)->value('id') ?? 0);
    }

    /**
     * Limits a receipt query to the rows the user may see.
     */
    public function apply(Builder $query, User $user): Builder
    {
        $representativeId = $this->restrictedRepresentativeId($user);
        if ($representativeId !== null) {
            $query->where('sales_representative_id', $representativeId);
        }

        return $query;
    }

    public function canSee(User $user, CustomerReceipt $receipt): bool
    {
        $representativeId = $this->restrictedRepresentativeId($user);

        return $representativeId === null
            || ($representativeId !== 0 && (int) $receipt->sales_representative_id === $representativeId);
    }
}

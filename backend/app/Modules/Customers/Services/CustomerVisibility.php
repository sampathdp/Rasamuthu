<?php

namespace App\Modules\Customers\Services;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * Row-level scope for customers, the same rule sales invoices use: a user without
 * "master_data.customers.view_all" only sees customers whose default sales representative is
 * the representative linked to their own user. A user with no linked representative sees none.
 */
class CustomerVisibility
{
    /**
     * Null when the user may see every customer, otherwise the representative id they are
     * limited to (0 when they have no representative).
     */
    public function restrictedRepresentativeId(User $user): ?int
    {
        if ($user->hasPermission('master_data.customers.view_all')) {
            return null;
        }

        return (int) (SalesRepresentative::query()->where('user_id', $user->id)->value('id') ?? 0);
    }

    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function apply(Builder $query, User $user): Builder
    {
        $representativeId = $this->restrictedRepresentativeId($user);
        if ($representativeId !== null) {
            $query->where('default_sales_representative_id', $representativeId);
        }

        return $query;
    }

    public function canSee(User $user, Customer $customer): bool
    {
        $representativeId = $this->restrictedRepresentativeId($user);

        return $representativeId === null || (int) $customer->default_sales_representative_id === $representativeId;
    }
}

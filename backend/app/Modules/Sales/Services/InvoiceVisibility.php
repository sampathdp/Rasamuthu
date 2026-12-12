<?php

namespace App\Modules\Sales\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * Row-level scope for sales invoices: a user without "sales.invoices.view_all" only reaches
 * invoices of the sales representative linked to their own user. A user with no linked
 * representative reaches none. The list endpoint and every endpoint that addresses one invoice
 * by id apply the same rule, so an invoice id from another representative cannot be read or
 * acted on (out-of-scope invoices answer 404, as if they did not exist).
 */
class InvoiceVisibility
{
    /**
     * Null when the user may see every invoice, otherwise the representative id they are
     * limited to (0 when they have no representative).
     */
    public function restrictedRepresentativeId(User $user): ?int
    {
        if ($user->hasPermission('sales.invoices.view_all')) {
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
            $query->where('sales_representative_id', $representativeId);
        }

        return $query;
    }

    public function canSee(User $user, SalesInvoice $invoice): bool
    {
        $representativeId = $this->restrictedRepresentativeId($user);

        return $representativeId === null
            || ($representativeId !== 0 && (int) $invoice->sales_representative_id === $representativeId);
    }
}

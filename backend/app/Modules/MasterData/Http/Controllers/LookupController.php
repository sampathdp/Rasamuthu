<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Customers\Models\CustomerCategory;
use App\Modules\MasterData\Http\Resources\LookupResource;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Products\Models\PriceList;
use App\Modules\Representatives\Models\SalesRoute;
use App\Modules\Tax\Models\TaxCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Read-only reference lists whose ULIDs the master-data write APIs accept. Maintaining these
 * lists is not part of Phase 2.1.
 *
 * @tags Master Data - Lookups
 */
class LookupController extends Controller
{
    public function taxCategories(Request $request): AnonymousResourceCollection
    {
        return $this->list($request, TaxCategory::query());
    }

    public function paymentTerms(Request $request): AnonymousResourceCollection
    {
        return $this->list($request, PaymentTerm::query());
    }

    public function priceLists(Request $request): AnonymousResourceCollection
    {
        return $this->list($request, PriceList::query());
    }

    public function customerCategories(Request $request): AnonymousResourceCollection
    {
        return $this->list($request, CustomerCategory::query());
    }

    /**
     * Sales routes; "branch_id" (ULID) limits the list to one branch.
     */
    public function salesRoutes(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(['branch_id' => ['nullable', 'string', 'size:26']]);

        return $this->list($request, SalesRoute::query()->when(
            $validated['branch_id'] ?? null,
            fn ($q, string $ulid) => $q->whereHas('branch', fn ($r) => $r->where('ulid', $ulid)),
        ));
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private function list(Request $request, Builder $query): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name'], ['is_active' => ListQuery::BOOLEAN_FILTER]));

        $query->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')));
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return LookupResource::collection($query->paginate(ListQuery::perPage($validated)));
    }
}

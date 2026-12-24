<?php

namespace App\Modules\MobileSync\Services;

use App\Modules\Collections\Models\CustomerLedgerEntry;
use App\Modules\Collections\Services\CollectionLookupService;
use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Company;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\Customers\Http\Resources\CustomerResource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\InventoryVisibility;
use App\Modules\Products\Http\Resources\ProductCategoryResource;
use App\Modules\Products\Http\Resources\ProductResource;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Models\SalesRoute;
use App\Modules\Warehouses\Http\Resources\WarehouseResource;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Everything a sales representative's phone needs to create invoices without a connection:
 * the representative's customers, sellable products, prices, discount limits, credit balances
 * and the stock of their own warehouse, as of the moment of the request.
 *
 * Records use the same JSON shapes as the online endpoints, so the app can answer its normal
 * screens from the saved copy. The server still recalculates and validates every invoice when
 * it is synchronised; this snapshot only drives previews on the phone.
 */
class MobileSnapshotService
{
    public function __construct(
        private readonly CustomerVisibility $customerVisibility,
        private readonly InventoryVisibility $inventoryVisibility,
        private readonly CollectionLookupService $collections,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, Request $request): array
    {
        $today = BusinessClock::todayString();

        $customerQuery = Customer::query()->with(['branch', 'category', 'salesRoute', 'salesRepresentative', 'priceList', 'paymentTerm', 'taxCategory'])->orderBy('name');
        $this->customerVisibility->apply($customerQuery, $user);
        $customers = $customerQuery->get();

        $ownBranchId = SalesRepresentative::query()->where('user_id', $user->id)->value('branch_id');
        $products = Product::query()
            ->when($ownBranchId !== null, fn ($q) => $q->forBranch((int) $ownBranchId))
            ->with(['branch', 'category', 'baseUnit', 'salesUnit', 'purchaseUnit', 'taxCategory', 'units.unit', 'freeIssueScheme.freeProduct.baseUnit'])
            ->where('is_sellable', true)->where('status', 'active')
            ->orderBy('name')->get();

        $warehouses = Warehouse::query()->with(['branch', 'salesRepresentative'])
            ->where('is_active', true)->where('is_sellable_stock', true)
            ->when($this->inventoryVisibility->restrictedMasterWarehouseIds($user) !== null,
                fn ($q) => $q->whereIn('id', $this->inventoryVisibility->restrictedMasterWarehouseIds($user) ?: [0]))
            ->orderBy('code')->get();

        return [
            'generated_at' => now()->toIso8601ZuluString(),
            'business_date' => $today,
            'issuer' => $this->issuer($ownBranchId),
            'customers' => CustomerResource::collection($customers)->resolve($request),
            'customer_balances' => $this->customerBalances($customers->pluck('id')->all(), $customers),
            // Choices of the customer form, so a customer can be added without a connection.
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get()->map(fn (Branch $branch): ?array => PublicReference::of($branch))->all(),
            'sales_routes' => SalesRoute::query()->where('is_active', true)->orderBy('name')->get()->map(fn (SalesRoute $route): ?array => PublicReference::of($route))->all(),
            'products' => ProductResource::collection($products)->resolve($request),
            'categories' => ProductCategoryResource::collection(ProductCategory::query()->where('is_active', true)->orderBy('name')->get())->resolve($request),
            'warehouses' => WarehouseResource::collection($warehouses)->resolve($request),
            'stock' => $this->stock($user, $warehouses->pluck('id')->all()),
            'price_lists' => $this->priceLists(),
            'prices' => $this->prices($today),
            'stock_layers' => $this->stockLayers($user, $warehouses->pluck('id')->all()),
            'category_price_lists' => $this->categoryPriceLists(),
            'pricing' => [
                'use_customer_category_price_list' => (bool) config('erp.pricing.use_customer_category_price_list', false),
                'fall_back_to_default_price_list' => (bool) config('erp.pricing.fall_back_to_default_price_list', false),
            ],
            'discount_limits' => $this->discountLimits($today),
            // For part payments taken with a credit sale while offline.
            'payment_methods' => $user->hasPermission('collections.receipts.create') ? $this->collections->paymentMethods() : [],
            'collection_accounts' => $user->hasPermission('collections.receipts.create') ? $this->collections->cashBankAccounts($user) : [],
        ];
    }

    /**
     * Who the phone prints at the top of receipts: the representative's branch when it has its
     * own registered name, otherwise the company.
     *
     * @return array<string, mixed>
     */
    private function issuer(mixed $branchId): array
    {
        $branch = $branchId === null ? null : Branch::query()->find($branchId);
        $source = $branch?->legal_name !== null ? $branch : Company::query()->first();
        if ($source === null) {
            return [];
        }
        $isBranch = $source instanceof Branch;

        return [
            'legal_name' => $source->legal_name,
            'trading_name' => $isBranch ? null : $source->trading_name,
            'address_line1' => $source->address_line1,
            'address_line2' => $source->address_line2,
            'city' => $source->city,
            'phone' => $source->phone,
            'email' => $isBranch ? null : $source->email,
            'vat_registration_number' => $isBranch ? $source->vat_registration_number : null,
        ];
    }

    /**
     * Open receivable per customer, keyed by the customer's public id.
     *
     * @param  list<int>  $ids
     * @return array<string, string>
     */
    private function customerBalances(array $ids, $customers): array
    {
        $sums = CustomerLedgerEntry::query()->whereIn('customer_id', $ids)
            ->selectRaw('customer_id, COALESCE(SUM(debit - credit), 0) AS balance')->groupBy('customer_id')
            ->pluck('balance', 'customer_id');

        $balances = [];
        foreach ($customers as $customer) {
            $balances[$customer->ulid] = number_format((float) ($sums[$customer->id] ?? 0), 2, '.', '');
        }

        return $balances;
    }

    /**
     * @param  list<int>  $warehouseIds
     * @return list<array<string, mixed>>
     */
    private function stock(User $user, array $warehouseIds): array
    {
        $allowed = $this->inventoryVisibility->restrictedWarehouseIds($user);

        return DB::table('inventory_valuations as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('warehouses as w', 'w.id', '=', 'v.warehouse_id')
            ->join('units_of_measure as u', 'u.id', '=', 'p.base_unit_id')
            ->whereIn('v.warehouse_id', $allowed === null ? $warehouseIds : (array_values(array_intersect($allowed, $warehouseIds)) ?: [0]))
            ->select(['p.ulid as product_id', 'p.code as product_code', 'p.name as product_name', 'w.ulid as warehouse_id', 'w.code as warehouse_code', 'w.name as warehouse_name', 'u.code as unit', 'v.quantity', 'v.updated_at'])
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
    }

    /**
     * Stock of each warehouse in the order it is sold (FIFO), with the batch prices, so the phone
     * can price a sale without a connection. Quantities are in the product's base unit.
     *
     * @param  list<int>  $warehouseIds
     * @return list<array<string, mixed>>
     */
    private function stockLayers(User $user, array $warehouseIds): array
    {
        $allowed = $this->inventoryVisibility->restrictedWarehouseIds($user);
        $layers = DB::table('stock_layers as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->whereIn('l.warehouse_id', $allowed === null ? $warehouseIds : (array_values(array_intersect($allowed, $warehouseIds)) ?: [0]))
            ->where('l.remaining_quantity', '>', 0)
            ->orderBy('l.layer_date')->orderBy('l.id')
            ->get(['l.id', 'p.ulid as product_id', 'w.ulid as warehouse_id', 'l.remaining_quantity']);
        $prices = DB::table('stock_layer_prices as sp')
            ->join('price_lists as pl', 'pl.id', '=', 'sp.price_list_id')
            ->join('units_of_measure as u', 'u.id', '=', 'sp.unit_id')
            ->whereIn('sp.stock_layer_id', $layers->pluck('id'))
            ->orderBy('sp.id')
            ->get(['sp.stock_layer_id', 'pl.ulid as price_list_id', 'u.ulid as unit_id', 'sp.price'])
            ->groupBy('stock_layer_id');

        return $layers->map(fn (object $layer): array => [
            'product_id' => $layer->product_id,
            'warehouse_id' => $layer->warehouse_id,
            'quantity' => (string) $layer->remaining_quantity,
            'prices' => array_values($prices->get($layer->id, collect())->map(fn (object $price): array => [
                'price_list_id' => $price->price_list_id, 'unit_id' => $price->unit_id, 'price' => (string) $price->price,
            ])->all()),
        ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function priceLists(): array
    {
        return DB::table('price_lists')->where('is_active', true)
            ->select(['ulid as id', 'code', 'name', 'currency_code', 'prices_include_tax', 'is_default'])
            ->get()
            ->map(fn ($row): array => ['prices_include_tax' => (bool) $row->prices_include_tax, 'is_default' => (bool) $row->is_default] + (array) $row)
            ->all();
    }

    /**
     * Active prices whose window contains the business date.
     *
     * @return list<array<string, mixed>>
     */
    private function prices(string $today): array
    {
        return DB::table('product_prices as pp')
            ->join('price_lists as pl', 'pl.id', '=', 'pp.price_list_id')
            ->join('products as p', 'p.id', '=', 'pp.product_id')
            ->join('units_of_measure as u', 'u.id', '=', 'pp.unit_id')
            ->where('pl.is_active', true)->where('pp.is_active', true)
            ->where('pp.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('pp.effective_to')->orWhere('pp.effective_to', '>=', $today))
            ->select(['pl.ulid as price_list_id', 'p.ulid as product_id', 'u.ulid as unit_id', 'u.code as unit_code', 'pp.price', 'pp.minimum_price', 'pp.effective_from', 'pp.effective_to'])
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
    }

    /**
     * Customer category public id => default price list public id (used only when enabled).
     *
     * @return array<string, string>
     */
    private function categoryPriceLists(): array
    {
        return DB::table('customer_categories as cc')
            ->join('price_lists as pl', 'pl.id', '=', 'cc.default_price_list_id')
            ->pluck('pl.ulid', 'cc.ulid')
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function discountLimits(string $today): array
    {
        return DB::table('discount_limits as d')
            ->leftJoin('products as p', 'p.id', '=', 'd.product_id')
            ->leftJoin('customers as c', 'c.id', '=', 'd.customer_id')
            ->leftJoin('customer_categories as cc', 'cc.id', '=', 'd.customer_category_id')
            ->where('d.is_active', true)
            ->where('d.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('d.effective_to')->orWhere('d.effective_to', '>=', $today))
            ->orderBy('d.code')
            ->select(['d.code', 'p.ulid as product_id', 'c.ulid as customer_id', 'cc.ulid as customer_category_id', 'd.max_discount_percent', 'd.max_discount_amount'])
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
    }
}

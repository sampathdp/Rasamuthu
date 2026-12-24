<?php

namespace App\Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Services\SpreadsheetImporter;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Http\Requests\StoreProductRequest;
use App\Modules\Products\Http\Requests\UpdateProductRequest;
use App\Modules\Products\Http\Resources\ProductResource;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\ProductImportService;
use App\Modules\Products\Services\ProductService;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @tags Master Data - Products
 */
class ProductController extends Controller
{
    private const RELATIONS = ['branch', 'category', 'baseUnit', 'salesUnit', 'purchaseUnit', 'taxCategory', 'units.unit', 'freeIssueScheme.freeProduct.baseUnit'];

    public function __construct(private readonly ProductService $products) {}

    /**
     * List products. "search" matches code, name, short name and barcode.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name', 'product_type', 'created_at'], [
            'status' => ['nullable', Rule::enum(MasterDataStatus::class)],
            'product_type' => ['nullable', Rule::enum(ProductType::class)],
            'category_id' => ['nullable', 'string', 'size:26'],
            'branch_id' => ['nullable', 'string', 'size:26'],
            'is_sellable' => ListQuery::BOOLEAN_FILTER,
            'is_purchasable' => ListQuery::BOOLEAN_FILTER,
            'is_stock_tracked' => ListQuery::BOOLEAN_FILTER,
        ]));

        $query = Product::query()->with(self::RELATIONS)
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['product_type'] ?? null, fn ($q, string $type) => $q->where('product_type', $type))
            ->when($validated['category_id'] ?? null, fn ($q, string $ulid) => $q->whereHas('category', fn ($c) => $c->where('ulid', $ulid)));
        if (isset($validated['branch_id'])) {
            $query->forBranch((int) Branch::query()->where('ulid', $validated['branch_id'])->value('id'));
        }
        // A sales representative only ever sells the products of their own branch.
        $ownBranchId = SalesRepresentative::query()->where('user_id', $request->user()?->id)->value('branch_id');
        if ($ownBranchId !== null) {
            $query->forBranch((int) $ownBranchId);
        }
        foreach (['is_sellable', 'is_purchasable', 'is_stock_tracked'] as $flag) {
            if (isset($validated[$flag])) {
                $query->where($flag, $request->boolean($flag));
            }
        }

        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'short_name', 'barcode']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'name');

        return ProductResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->products->create($request->payload());

        return ApiResponse::success(new ProductResource($product->load(self::RELATIONS)), 201);
    }

    /**
     * Import products from spreadsheet rows (one object per row, keyed by column header).
     * Existing codes are updated when the user may update products. All or nothing: any
     * invalid row answers IMPORT_FAILED with the errors per row and nothing is written.
     */
    public function import(Request $request, ProductImportService $import): JsonResponse
    {
        $validated = $request->validate([
            'rows' => ['required', 'array', 'list', 'min:1', 'max:'.SpreadsheetImporter::MAX_ROWS],
            'rows.*' => ['array'],
        ]);

        return ApiResponse::success($import->import($validated['rows'], (bool) $request->user()?->can('master_data.products.update')));
    }

    public function show(Product $product): ProductResource
    {
        return new ProductResource($product->load(self::RELATIONS));
    }

    public function update(UpdateProductRequest $request, Product $product): ProductResource
    {
        return new ProductResource($this->products->update($product, $request->payload())->load(self::RELATIONS));
    }

    public function activate(Product $product): ProductResource
    {
        return new ProductResource($this->products->setStatus($product, MasterDataStatus::Active)->load(self::RELATIONS));
    }

    public function deactivate(Product $product): ProductResource
    {
        return new ProductResource($this->products->setStatus($product, MasterDataStatus::Inactive)->load(self::RELATIONS));
    }

    /**
     * Archive a product that has never been used in a transaction. Used products return
     * 409 RECORD_IN_USE and must be deactivated instead.
     */
    public function destroy(Product $product): JsonResponse
    {
        $this->products->archive($product);

        return ApiResponse::success(['archived' => true]);
    }
}

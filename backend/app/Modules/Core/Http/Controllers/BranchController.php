<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\ListQuery;
use App\Modules\Core\Http\Requests\StoreBranchRequest;
use App\Modules\Core\Http\Requests\UpdateBranchRequest;
use App\Modules\Core\Http\Resources\BranchResource;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Services\BranchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @tags Master Data - Branches
 */
class BranchController extends Controller
{
    public function __construct(private readonly BranchService $branches) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(ListQuery::rules(['code', 'name'], ['is_active' => ListQuery::BOOLEAN_FILTER]));

        $query = Branch::query()->when(isset($validated['is_active']), fn ($q) => $q->where('is_active', $request->boolean('is_active')));
        ListQuery::search($query, $validated['search'] ?? null, ['code', 'name', 'city']);
        ListQuery::sort($query, $validated['sort'] ?? null, 'code');

        return BranchResource::collection($query->paginate(ListQuery::perPage($validated)));
    }

    public function store(StoreBranchRequest $request): JsonResponse
    {
        return ApiResponse::success(new BranchResource($this->branches->create($request->validated())), 201);
    }

    public function show(Branch $branch): BranchResource
    {
        return new BranchResource($branch);
    }

    public function update(UpdateBranchRequest $request, Branch $branch): BranchResource
    {
        return new BranchResource($this->branches->update($branch, $request->validated()));
    }

    public function activate(Branch $branch): BranchResource
    {
        return new BranchResource($this->branches->setActive($branch, true));
    }

    public function deactivate(Branch $branch): BranchResource
    {
        return new BranchResource($this->branches->setActive($branch, false));
    }
}

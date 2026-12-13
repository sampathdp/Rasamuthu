<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\ApiResponse;
use App\Modules\Core\Http\Requests\StoreCompanyRequest;
use App\Modules\Core\Http\Resources\CompanyResource;
use App\Modules\Core\Services\CompanyService;
use Illuminate\Http\JsonResponse;

/**
 * The single legal company (ADR-0003). `GET` returns `data: null` until it is created.
 *
 * @tags Master Data - Company
 */
class CompanyController extends Controller
{
    public function __construct(private readonly CompanyService $companies) {}

    public function show(): JsonResponse
    {
        $company = $this->companies->current();

        return ApiResponse::success($company === null ? null : new CompanyResource($company));
    }

    public function store(StoreCompanyRequest $request): JsonResponse
    {
        return ApiResponse::success(new CompanyResource($this->companies->create($request->validated())), 201);
    }

    public function update(StoreCompanyRequest $request): CompanyResource
    {
        $company = $this->companies->current()
            ?? throw new BusinessRuleException('COMPANY_NOT_CONFIGURED', 'Create the company record first.', status: 404);

        return new CompanyResource($this->companies->update($company, $request->validated()));
    }
}

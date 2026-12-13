<?php

namespace App\Modules\Core\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for the company record. The ERP runs for exactly one legal entity
 * (ADR-0003), so creation is refused once a company exists.
 */
class CompanyService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    public function current(): ?Company
    {
        return Company::query()->orderBy('id')->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Company
    {
        return DB::transaction(function () use ($data): Company {
            $data = $this->numbers->withMasterCode($data, 'company', 'companies');
            if (Company::query()->lockForUpdate()->exists()) {
                throw new BusinessRuleException('COMPANY_ALREADY_EXISTS', 'The company record already exists. Edit it instead.', status: 409);
            }

            $company = new Company($data + ['base_currency_code' => 'LKR', 'is_active' => true]);
            $company->save();
            $company->refresh();

            $this->auditLogger->record('company_created', 'settings', $company, newValues: $company->only(array_keys($data)));

            return $company;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Company $company, array $data): Company
    {
        return DB::transaction(function () use ($company, $data): Company {
            $company->fill($data);

            if ($company->isDirty()) {
                $this->auditLogger->recordModelChanges('company_updated', 'settings', $company);
                $company->save();
            }

            return $company;
        });
    }
}

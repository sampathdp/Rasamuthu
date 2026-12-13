<?php

namespace App\Modules\Core\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for branches. The system has exactly one legal company (ADR-0003); new
 * branches always belong to it, and at most one branch is the head office.
 */
class BranchService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Branch
    {
        return DB::transaction(function () use ($data): Branch {
            $data = $this->numbers->withMasterCode($data, 'branch', 'branches');
            $companyId = Company::query()->value('id');
            if ($companyId === null) {
                throw new BusinessRuleException('COMPANY_NOT_CONFIGURED', 'Create the company record before adding branches.');
            }

            $branch = new Branch($data + ['company_id' => $companyId, 'is_active' => true, 'is_head_office' => false]);
            $this->assertSingleHeadOffice($branch);
            $branch->save();
            $branch->refresh();

            $this->auditLogger->record('branch_created', 'master_data', $branch, newValues: $branch->only(array_keys($data)));

            return $branch;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Branch $branch, array $data): Branch
    {
        return DB::transaction(function () use ($branch, $data): Branch {
            $branch->fill($data);
            $this->assertSingleHeadOffice($branch);

            if ($branch->isDirty()) {
                $this->auditLogger->recordModelChanges('branch_updated', 'master_data', $branch);
                $branch->save();
            }

            return $branch;
        });
    }

    public function setActive(Branch $branch, bool $active): Branch
    {
        return DB::transaction(function () use ($branch, $active): Branch {
            if ($branch->is_active === $active) {
                return $branch;
            }
            if (! $active && $branch->is_head_office) {
                throw new BusinessRuleException('HEAD_OFFICE_CANNOT_BE_DEACTIVATED', 'The head office branch cannot be deactivated.', status: 409);
            }

            $branch->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'branch_activated' : 'branch_deactivated', 'master_data', $branch);
            $branch->save();

            return $branch;
        });
    }

    private function assertSingleHeadOffice(Branch $branch): void
    {
        if (! $branch->is_head_office) {
            return;
        }

        $other = Branch::query()->where('is_head_office', true)
            ->when($branch->exists, fn ($query) => $query->whereKeyNot($branch->id))
            ->value('code');
        if ($other !== null) {
            throw new BusinessRuleException('HEAD_OFFICE_EXISTS', "Branch {$other} is already the head office.");
        }
    }
}

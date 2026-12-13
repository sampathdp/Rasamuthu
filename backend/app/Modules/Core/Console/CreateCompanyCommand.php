<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Http\Requests\StoreCompanyRequest;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Services\BranchService;
use App\Modules\Core\Services\CompanyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Bootstraps the single legal company (ADR-0003), and optionally its head-office branch,
 * so branches can then be added from the web app.
 */
class CreateCompanyCommand extends Command
{
    protected $signature = 'erp:create-company
        {--code= : Company code (generated as CMP-01 when omitted)}
        {--legal-name= : Registered legal name}
        {--trading-name= : Trading name printed on documents}
        {--brn= : Business registration number}
        {--tin= : Taxpayer identification number}
        {--address= : Address line 1}
        {--city= : City}
        {--phone= : Phone}
        {--email= : Email}
        {--currency=LKR : Base currency code}
        {--fy-start=4 : Financial year start month (1-12)}
        {--head-office= : Also create a head-office branch with this code, e.g. HO}
        {--head-office-name=Head Office : Name of the head-office branch}';

    protected $description = 'Create the company record (and optionally its head-office branch)';

    public function handle(CompanyService $companies, BranchService $branches): int
    {
        if ($companies->current() !== null) {
            $this->error('The company record already exists. Edit it from Settings > Business & Branches.');

            return self::FAILURE;
        }

        $data = array_filter([
            'code' => $this->option('code'),
            'legal_name' => $this->option('legal-name') ?: $this->ask('Legal name'),
            'trading_name' => $this->option('trading-name'),
            'business_registration_number' => $this->option('brn'),
            'taxpayer_identification_number' => $this->option('tin'),
            'address_line1' => $this->option('address'),
            'city' => $this->option('city'),
            'phone' => $this->option('phone'),
            'email' => $this->option('email'),
            'base_currency_code' => strtoupper((string) $this->option('currency')),
            'financial_year_start_month' => (int) $this->option('fy-start'),
        ], fn ($value) => $value !== null && $value !== '');

        $validator = Validator::make($data, StoreCompanyRequest::fieldRules());
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $company = $companies->create($validator->validated());
        $this->info("Company [{$company->code}] {$company->legal_name} created.");

        $headOffice = $this->option('head-office');
        if (is_string($headOffice) && $headOffice !== '') {
            try {
                $branch = $branches->create(array_filter([
                    'code' => $headOffice,
                    'name' => (string) $this->option('head-office-name'),
                    'address_line1' => $company->address_line1,
                    'city' => $company->city,
                    'phone' => $company->phone,
                    'is_head_office' => ! Branch::query()->where('is_head_office', true)->exists(),
                ], fn ($value) => $value !== null));
                $this->info("Head-office branch [{$branch->code}] created.");
            } catch (BusinessRuleException $e) {
                $this->warn('Head-office branch not created: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

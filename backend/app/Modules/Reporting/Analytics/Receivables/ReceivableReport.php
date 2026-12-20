<?php

namespace App\Modules\Reporting\Analytics\Receivables;

use App\Modules\Reporting\Engine\QueryReport;

abstract class ReceivableReport extends QueryReport
{
    public function group(): string
    {
        return 'receivables';
    }

    public function dateBasis(): string
    {
        return 'As at today.';
    }

    public function permissions(): array
    {
        return ['reports.receivables.view'];
    }

    public function scope(): ?string
    {
        return 'customers';
    }

    public function filters(): array
    {
        return ['branch_id', 'sales_representative_id', 'sales_route_id', 'customer_id', 'customer_category_id'];
    }
}

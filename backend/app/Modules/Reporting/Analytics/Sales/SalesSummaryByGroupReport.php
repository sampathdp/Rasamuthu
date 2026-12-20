<?php

namespace App\Modules\Reporting\Analytics\Sales;

class SalesSummaryByGroupReport extends SalesByPeriodReport
{
    public function key(): string
    {
        return 'sales-summary';
    }

    public function title(): string
    {
        return 'Sales summary';
    }

    public function description(): string
    {
        return 'Posted sales less posted returns, grouped by period, representative, branch or route.';
    }
}

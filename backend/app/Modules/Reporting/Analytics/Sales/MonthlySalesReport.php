<?php

namespace App\Modules\Reporting\Analytics\Sales;

class MonthlySalesReport extends SalesByPeriodReport
{
    public function key(): string
    {
        return 'monthly-sales';
    }

    public function title(): string
    {
        return 'Monthly sales';
    }

    public function description(): string
    {
        return 'Sales of each month, with the previous period for comparison.';
    }

    protected function fixedGroup(): ?string
    {
        return 'month';
    }
}

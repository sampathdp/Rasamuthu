<?php

namespace App\Modules\Reporting\Analytics\Sales;

class DailySalesReport extends SalesByPeriodReport
{
    public function key(): string
    {
        return 'daily-sales';
    }

    public function title(): string
    {
        return 'Daily sales';
    }

    public function description(): string
    {
        return 'Sales of each day, with the previous period for comparison.';
    }

    protected function fixedGroup(): ?string
    {
        return 'day';
    }
}

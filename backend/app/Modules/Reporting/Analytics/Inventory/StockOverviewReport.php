<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StockOverviewReport extends InventoryReport
{
    public function key(): string
    {
        return 'stock-overview';
    }

    public function title(): string
    {
        return 'Stock overview';
    }

    public function description(): string
    {
        return 'Stock of each product across the warehouses you may see, in its base unit.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('category', 'Category'),
            Column::text('unit', 'Unit'),
            Column::qty('available', 'Available'),
            Column::qty('reserved', 'Reserved'),
            Column::qty('total_quantity', 'Total'),
        ];
    }

    public function searchable(): array
    {
        return ['product_code', 'product_name'];
    }

    public function defaultSort(): ?string
    {
        return 'product_code';
    }

    public function query(ReportContext $context): Builder
    {
        return $this->stock(DB::table('inventory_balances as s'), $context)
            ->groupBy('p.id', 'p.code', 'p.name', 'pc.name', 'u.code')
            ->selectRaw('p.code AS product_code, p.name AS product_name, pc.name AS category, u.code AS unit')
            ->selectRaw('SUM(s.quantity_on_hand - s.quantity_reserved) AS available, SUM(s.quantity_reserved) AS reserved, SUM(s.quantity_on_hand) AS total_quantity');
    }
}

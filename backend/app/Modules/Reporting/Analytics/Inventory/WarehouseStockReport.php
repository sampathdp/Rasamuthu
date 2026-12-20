<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class WarehouseStockReport extends InventoryReport
{
    public function key(): string
    {
        return 'warehouse-stock';
    }

    public function title(): string
    {
        return 'Warehouse-wise stock';
    }

    public function description(): string
    {
        return 'Stock of each product in each warehouse, in its base unit.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('warehouse', 'Warehouse'),
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('unit', 'Unit'),
            Column::qty('available', 'Available'),
            Column::qty('reserved', 'Reserved'),
            Column::qty('total_quantity', 'Total'),
        ];
    }

    public function searchable(): array
    {
        return ['warehouse', 'product_code', 'product_name'];
    }

    public function defaultSort(): ?string
    {
        return 'warehouse';
    }

    public function query(ReportContext $context): Builder
    {
        return $this->stock(DB::table('inventory_balances as s'), $context)
            ->groupBy('w.id', 'w.name', 'p.id', 'p.code', 'p.name', 'u.code')
            ->selectRaw('w.name AS warehouse, p.code AS product_code, p.name AS product_name, u.code AS unit')
            ->selectRaw('SUM(s.quantity_on_hand - s.quantity_reserved) AS available, SUM(s.quantity_reserved) AS reserved, SUM(s.quantity_on_hand) AS total_quantity');
    }
}

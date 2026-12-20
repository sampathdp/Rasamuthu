<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StockValuationReport extends InventoryReport
{
    public function key(): string
    {
        return 'stock-valuation';
    }

    public function title(): string
    {
        return 'Stock valuation';
    }

    public function description(): string
    {
        return 'Weighted-average cost and value of current stock, as the inventory ledger holds them.';
    }

    public function permissions(): array
    {
        return ['reports.inventory.view', 'inventory.costs.view'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('warehouse', 'Warehouse'),
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('unit', 'Unit'),
            Column::qty('quantity', 'Quantity'),
            Column::money('average_cost', 'Average cost', total: false),
            Column::money('value', 'Value'),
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
        return $this->stock(DB::table('inventory_valuations as s'), $context)
            ->where(fn (Builder $q) => $q->where('s.quantity', '<>', 0)->orWhere('s.total_value', '<>', 0))
            ->selectRaw('w.name AS warehouse, p.code AS product_code, p.name AS product_name, u.code AS unit')
            ->selectRaw('s.quantity, s.average_unit_cost AS average_cost, s.total_value AS value');
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [$this->card('Stock value', $totals['value'] ?? '0.00', note: 'Weighted-average cost')];
    }
}

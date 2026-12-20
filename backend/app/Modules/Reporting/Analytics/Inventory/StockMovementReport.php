<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StockMovementReport extends InventoryReport
{
    public function key(): string
    {
        return 'stock-movements';
    }

    public function title(): string
    {
        return 'Stock movements';
    }

    public function description(): string
    {
        return 'Every stock ledger movement. Balance is the stock of the product in that warehouse after the movement.';
    }

    public function dateBasis(): string
    {
        return 'Movement date.';
    }

    public function filters(): array
    {
        return ['period', ...parent::filters()];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::date('movement_date', 'Date'),
            Column::text('product_name', 'Product'),
            Column::text('warehouse', 'Warehouse'),
            Column::text('movement_type', 'Transaction'),
            Column::text('reference', 'Reference'),
            Column::qty('quantity_in', 'In'),
            Column::qty('quantity_out', 'Out'),
            Column::qty('balance', 'Balance'),
        ];
    }

    public function searchable(): array
    {
        return ['product_name', 'reference'];
    }

    public function defaultSort(): ?string
    {
        return '-entry';
    }

    public function query(ReportContext $context): Builder
    {
        // "entry" is the order the ledger was written in, so balances read in sequence.
        return $this->stock(DB::table('stock_movements as s'), $context)
            ->whereBetween('s.movement_date', [$context->from(), $context->to()])
            ->selectRaw('CONCAT(s.movement_date, LPAD(s.id, 20, 0)) AS entry')
            ->selectRaw('s.movement_date, p.name AS product_name, w.name AS warehouse, s.movement_type, s.source_reference AS reference')
            ->selectRaw('CASE WHEN s.quantity > 0 THEN s.quantity ELSE 0 END AS quantity_in')
            ->selectRaw('CASE WHEN s.quantity < 0 THEN -s.quantity ELSE 0 END AS quantity_out')
            ->selectRaw('s.valuation_quantity_after AS balance');
    }
}

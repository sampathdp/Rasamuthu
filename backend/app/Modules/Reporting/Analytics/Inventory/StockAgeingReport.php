<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** How long the stock on hand has been held, from the dates of its FIFO layers. */
class StockAgeingReport extends InventoryReport
{
    /** column => [label, youngest age in days, oldest age in days or null] */
    private const BANDS = [
        'age_0_30' => ['0-30 days', null, 30],
        'age_31_60' => ['31-60 days', 31, 60],
        'age_61_90' => ['61-90 days', 61, 90],
        'age_over_90' => ['Over 90 days', 91, null],
    ];

    public function key(): string
    {
        return 'stock-ageing';
    }

    public function title(): string
    {
        return 'Stock ageing';
    }

    public function description(): string
    {
        return 'Quantity in stock by days since it was made or received, per product and warehouse.';
    }

    public function dateBasis(): string
    {
        return 'Age today of each batch in stock.';
    }

    public function columns(ReportContext $context): array
    {
        $columns = [
            Column::text('warehouse', 'Warehouse'),
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('unit', 'Unit'),
        ];
        foreach (self::BANDS as $key => [$label]) {
            $columns[] = Column::qty($key, $label);
        }
        $columns[] = Column::qty('quantity', 'Total');
        $columns[] = Column::date('oldest', 'Oldest batch');
        if ($context->seesCost) {
            $columns[] = Column::money('value', 'Value');
            $columns[] = Column::money('value_over_90', 'Value over 90 days');
        }

        return $columns;
    }

    public function searchable(): array
    {
        return ['warehouse', 'product_code', 'product_name'];
    }

    public function defaultSort(): ?string
    {
        return 'oldest';
    }

    public function query(ReportContext $context): Builder
    {
        $query = $this->stock(DB::table('stock_layers as s'), $context)
            ->where('s.remaining_quantity', '>', 0)
            ->groupBy('s.warehouse_id', 's.product_id', 'w.name', 'p.code', 'p.name', 'u.code')
            ->selectRaw('w.name AS warehouse, p.code AS product_code, p.name AS product_name, u.code AS unit')
            ->selectRaw('SUM(s.remaining_quantity) AS quantity, MIN(s.layer_date) AS oldest');

        foreach (self::BANDS as $key => [, $from, $to]) {
            [$sql, $bindings] = match (true) {
                $from === null => ['DATEDIFF(?, s.layer_date) <= ?', [$context->today, $to]],
                $to === null => ['DATEDIFF(?, s.layer_date) >= ?', [$context->today, $from]],
                default => ['DATEDIFF(?, s.layer_date) BETWEEN ? AND ?', [$context->today, $from, $to]],
            };
            $query->selectRaw("SUM(CASE WHEN {$sql} THEN s.remaining_quantity ELSE 0 END) AS {$key}", $bindings);
        }

        if ($context->seesCost) {
            $query->selectRaw('SUM(s.remaining_value) AS value')
                ->selectRaw('SUM(CASE WHEN DATEDIFF(?, s.layer_date) > 90 THEN s.remaining_value ELSE 0 END) AS value_over_90', [$context->today]);
        }

        return $query;
    }
}

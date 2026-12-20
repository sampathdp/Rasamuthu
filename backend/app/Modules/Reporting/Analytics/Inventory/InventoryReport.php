<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

/** Stock reports read the inventory engine's own balances, movements and valuations. */
abstract class InventoryReport extends QueryReport
{
    public function group(): string
    {
        return 'inventory';
    }

    public function dateBasis(): string
    {
        return 'Current stock.';
    }

    public function permissions(): array
    {
        return ['reports.inventory.view'];
    }

    public function filters(): array
    {
        return ['branch_id', 'warehouse_id', 'product_id', 'product_category_id'];
    }

    /**
     * Joins products ("p"), warehouses ("w"), categories ("pc") and units ("u") to a stock
     * table aliased "s", and applies the filters and the warehouses the user may see.
     */
    protected function stock(Builder $query, ReportContext $context): Builder
    {
        $query->join('products as p', 'p.id', '=', 's.product_id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->join('units_of_measure as u', 'u.id', '=', 'p.base_unit_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id');

        if ($context->warehouseIds !== null) {
            $query->whereIn('s.warehouse_id', $context->warehouseIds ?: [0]);
        }

        return $context->constrain($query, [
            'branch_id' => 'w.branch_id',
            'warehouse_id' => 's.warehouse_id',
            'product_id' => 's.product_id',
            'product_category_id' => 'p.product_category_id',
        ]);
    }
}

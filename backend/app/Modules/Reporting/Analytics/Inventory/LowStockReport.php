<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LowStockReport extends InventoryReport
{
    public function key(): string
    {
        return 'low-stock';
    }

    public function title(): string
    {
        return 'Low stock';
    }

    public function description(): string
    {
        return 'Active products at or below the reorder level set on the product. Products without a reorder level are not listed.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::text('unit', 'Unit'),
            Column::qty('on_hand', 'On hand'),
            Column::qty('reorder_level', 'Reorder level'),
            Column::qty('shortfall', 'Below by'),
            Column::qty('reorder_quantity', 'Reorder quantity'),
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
        $held = $this->stock(DB::table('inventory_balances as s'), $context)
            ->groupBy('s.product_id')
            ->selectRaw('s.product_id, SUM(s.quantity_on_hand) AS on_hand');

        // Starts from the products, so one with no stock at all is listed too.
        $query = DB::table('products as p')
            ->join('units_of_measure as u', 'u.id', '=', 'p.base_unit_id')
            ->leftJoinSub($held, 'h', 'h.product_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->where('p.status', 'active')
            ->where('p.reorder_level', '>', 0)
            ->whereRaw('COALESCE(h.on_hand, 0) <= p.reorder_level')
            ->selectRaw('p.code AS product_code, p.name AS product_name, u.code AS unit, COALESCE(h.on_hand, 0) AS on_hand')
            ->selectRaw('p.reorder_level, p.reorder_level - COALESCE(h.on_hand, 0) AS shortfall, p.reorder_quantity');

        // A product belongs to one branch, or to all of them.
        if ($context->branchId !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('p.branch_id')->orWhere('p.branch_id', $context->branchId));
        }

        return $context->constrain($query, ['product_id' => 'p.id', 'product_category_id' => 'p.product_category_id']);
    }
}

<?php

namespace App\Modules\Reporting\Analytics\Inventory;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The FIFO layers in stock, in the order they will be sold, with their batch sale prices. */
class StockBatchesReport extends InventoryReport
{
    public function key(): string
    {
        return 'stock-batches';
    }

    public function title(): string
    {
        return 'Stock batches (FIFO)';
    }

    public function description(): string
    {
        return 'Each batch still in stock, oldest first: the order it will be sold in, with its sale price per base unit on each price list.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('warehouse', 'Warehouse'),
            Column::text('product_code', 'Code'),
            Column::text('product_name', 'Product'),
            Column::date('batch_date', 'Batch date'),
            Column::text('batch', 'Batch'),
            Column::int('age_days', 'Age (days)', total: false),
            Column::qty('quantity', 'Quantity'),
            Column::text('unit', 'Unit'),
            ...array_map(fn (object $list): Column => Column::money("price_{$list->id}", "{$list->name} price", total: false), $this->priceLists()),
            ...($context->seesCost ? [Column::money('unit_cost', 'Unit cost', total: false), Column::money('value', 'Value')] : []),
        ];
    }

    public function searchable(): array
    {
        return ['warehouse', 'product_code', 'product_name', 'batch'];
    }

    public function defaultSort(): ?string
    {
        return 'fifo';
    }

    public function query(ReportContext $context): Builder
    {
        $query = $this->stock(DB::table('stock_layers as s'), $context)
            ->leftJoin('inventory_batches as b', 'b.id', '=', 's.batch_id')
            ->where('s.remaining_quantity', '>', 0)
            ->selectRaw("CONCAT(w.name, '|', p.code, '|', s.layer_date, '|', LPAD(s.id, 20, 0)) AS fifo")
            ->selectRaw('w.name AS warehouse, p.code AS product_code, p.name AS product_name, u.code AS unit')
            ->selectRaw("s.layer_date AS batch_date, CONVERT(COALESCE(s.batch_reference, b.batch_number, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS batch")
            ->selectRaw('DATEDIFF(?, s.layer_date) AS age_days', [$context->today])
            ->selectRaw('s.remaining_quantity AS quantity');

        if ($context->seesCost) {
            $query->selectRaw('s.unit_cost, s.remaining_value AS value');
        }

        // A price recorded for a pack is shown per base unit; a base unit price wins over it.
        foreach ($this->priceLists() as $list) {
            $query->selectRaw('(SELECT ROUND(sp.price / COALESCE(pu.factor_to_base, 1), 4) FROM stock_layer_prices sp
                LEFT JOIN product_units pu ON pu.product_id = p.id AND pu.unit_id = sp.unit_id
                WHERE sp.stock_layer_id = s.id AND sp.price_list_id = ?
                ORDER BY sp.unit_id = p.base_unit_id DESC, sp.id LIMIT 1) AS `price_'.(int) $list->id.'`', [$list->id]);
        }

        return $query;
    }

    /** @return list<object{id: int, name: string}> */
    private function priceLists(): array
    {
        return array_values(DB::table('price_lists')->where('is_active', true)->orderBy('id')->get(['id', 'name'])->all());
    }
}

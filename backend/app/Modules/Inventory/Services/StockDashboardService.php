<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Core\Support\BranchAccess;
use App\Modules\Inventory\Services\LoadingSheetService as Sheets;
use App\Modules\Warehouses\Enums\WarehouseType;
use Illuminate\Support\Facades\DB;

/**
 * Management view of where the stock is: main warehouses, every representative, the day's transfers,
 * sales per representative and returned/damaged goods. Everything is aggregated in SQL
 * from the balance projection, posted transfers and posted invoices; no ledger scans.
 */
class StockDashboardService
{
    /**
     * @return array<string, mixed>
     */
    public function build(string $dateFrom, string $dateTo, bool $withCosts): array
    {
        $stock = DB::table('inventory_valuations')
            ->where('quantity', '<>', 0)
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id, COUNT(*) AS product_lines, SUM(quantity) AS total_quantity, SUM(total_value) AS total_value')
            ->get()->keyBy('warehouse_id');

        $warehouses = DB::table('warehouses as w')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'w.sales_representative_id')
            ->whereNull('w.deleted_at')
            ->when(BranchAccess::lockedBranchId(), fn ($q, int $id) => $q->where('w.branch_id', $id))
            ->orderBy('w.code')
            ->get(['w.id', 'w.ulid', 'w.code', 'w.name', 'w.warehouse_type', 'w.sales_representative_id', 'r.ulid as representative_ulid', 'r.code as representative_code', 'r.name as representative_name']);

        $sheetTotals = DB::table('stock_transfers as t')
            ->join('stock_transfer_items as i', 'i.stock_transfer_id', '=', 't.id')
            ->where('t.status', 'posted')
            ->whereNotNull('t.loading_sheet_number')
            ->whereBetween('t.transfer_date', [$dateFrom, $dateTo])
            ->groupBy('t.sales_representative_id', 't.transfer_type')
            ->selectRaw('t.sales_representative_id, t.transfer_type, SUM(i.base_quantity) AS quantity')
            ->get()->groupBy('sales_representative_id');

        $sold = DB::table('sales_invoice_items as li')
            ->join('sales_invoices as inv', 'inv.id', '=', 'li.sales_invoice_id')
            ->where('inv.status', 'posted')
            ->whereBetween('inv.invoice_date', [$dateFrom, $dateTo])
            ->groupBy('inv.warehouse_id')
            ->selectRaw('inv.warehouse_id, SUM(li.base_quantity) AS quantity')
            ->pluck('quantity', 'warehouse_id');

        $sales = DB::table('sales_invoices')
            ->where('status', 'posted')
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id, COUNT(*) AS invoices, SUM(grand_total) AS total')
            ->get()->keyBy('warehouse_id');

        $main = [];
        $representatives = [];
        $damaged = ['total_quantity' => '0.0000', 'product_lines' => 0];
        $mainTotals = ['total_quantity' => '0.0000', 'product_lines' => 0, 'value' => '0.0000'];

        foreach ($warehouses as $warehouse) {
            $row = $stock->get($warehouse->id);
            $quantity = $row !== null ? (string) $row->total_quantity : '0.0000';
            $lines = $row !== null ? (int) $row->product_lines : 0;
            $value = $row !== null ? (string) $row->total_value : '0.0000';
            $type = (string) $warehouse->warehouse_type;

            if ($type === WarehouseType::Representative->value) {
                $byType = ($sheetTotals->get($warehouse->sales_representative_id) ?? collect())->pluck('quantity', 'transfer_type');
                $representatives[] = [
                    'warehouse' => ['id' => $warehouse->ulid, 'code' => $warehouse->code, 'name' => $warehouse->name],
                    'sales_representative' => $warehouse->representative_ulid === null ? null : ['id' => $warehouse->representative_ulid, 'code' => $warehouse->representative_code, 'name' => $warehouse->representative_name],
                    'product_lines' => $lines,
                    'remaining_quantity' => $quantity,
                    'loaded_quantity' => $this->quantity($byType['representative_load'] ?? 0),
                    'returned_quantity' => $this->quantity($byType['representative_unload'] ?? 0),
                    'damaged_quantity' => $this->quantity($byType['representative_damage'] ?? 0),
                    'sold_quantity' => $this->quantity($sold[$warehouse->id] ?? 0),
                    'invoice_count' => (int) ($sales->get($warehouse->id)->invoices ?? 0),
                    'sales_total' => number_format((float) ($sales->get($warehouse->id)->total ?? 0), 2, '.', ''),
                    ...($withCosts ? ['stock_value' => $value] : []),
                ];

                continue;
            }

            if ($type === WarehouseType::Damaged->value) {
                $damaged['total_quantity'] = bcadd($damaged['total_quantity'], $quantity, 4);
                $damaged['product_lines'] += $lines;

                continue;
            }

            $main[] = [
                'id' => $warehouse->ulid, 'code' => $warehouse->code, 'name' => $warehouse->name, 'type' => $type,
                'product_lines' => $lines, 'total_quantity' => $quantity,
                ...($withCosts ? ['stock_value' => $value] : []),
            ];
            $mainTotals['total_quantity'] = bcadd($mainTotals['total_quantity'], $quantity, 4);
            $mainTotals['product_lines'] += $lines;
            $mainTotals['value'] = bcadd($mainTotals['value'], $value, 4);
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'main' => [
                'warehouses' => $main,
                'total_quantity' => $mainTotals['total_quantity'],
                'product_lines' => $mainTotals['product_lines'],
                ...($withCosts ? ['stock_value' => $mainTotals['value']] : []),
            ],
            'representatives' => $representatives,
            'damaged_stock' => $damaged,
            'transfers' => $this->transfers($dateFrom, $dateTo),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transfers(string $dateFrom, string $dateTo): array
    {
        $labels = array_map(fn (array $t): string => $t['transfer_type'], Sheets::TYPES);
        $counts = DB::table('stock_transfers')
            ->where('status', 'posted')
            ->when(BranchAccess::lockedBranchId(), fn ($q, int $id) => $q->where('branch_id', $id))
            ->whereNotNull('loading_sheet_number')
            ->whereBetween('transfer_date', [$dateFrom, $dateTo])
            ->groupBy('transfer_type')
            ->selectRaw('transfer_type, COUNT(*) AS sheets')
            ->pluck('sheets', 'transfer_type');

        $byType = [];
        foreach ($labels as $type => $transferType) {
            $byType[$type] = (int) ($counts[$transferType] ?? 0);
        }

        return ['sheet_count' => array_sum($byType), 'by_type' => $byType];
    }

    private function quantity(mixed $value): string
    {
        return number_format((float) $value, 4, '.', '');
    }
}

<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Services\LoadingSheetService as Sheets;
use App\Modules\Warehouses\Enums\WarehouseType;
use Illuminate\Support\Facades\DB;

/**
 * Management view of where the stock is: main warehouses, every vehicle, the day's transfers,
 * sales per vehicle/representative and returned/damaged goods. Everything is aggregated in SQL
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
            ->leftJoin('vehicles as v', 'v.id', '=', 'w.vehicle_id')
            ->whereNull('w.deleted_at')
            ->orderBy('w.code')
            ->get(['w.id', 'w.ulid', 'w.code', 'w.name', 'w.warehouse_type', 'w.vehicle_id', 'v.ulid as vehicle_ulid', 'v.code as vehicle_code', 'v.registration_number']);

        $sheetTotals = DB::table('stock_transfers as t')
            ->join('stock_transfer_items as i', 'i.stock_transfer_id', '=', 't.id')
            ->where('t.status', 'posted')
            ->whereNotNull('t.loading_sheet_number')
            ->whereBetween('t.transfer_date', [$dateFrom, $dateTo])
            ->groupBy('t.vehicle_id', 't.transfer_type')
            ->selectRaw('t.vehicle_id, t.transfer_type, SUM(i.base_quantity) AS quantity')
            ->get()->groupBy('vehicle_id');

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

        $representatives = DB::table('vehicle_assignments as va')
            ->join('sales_representatives as r', 'r.id', '=', 'va.sales_representative_id')
            ->whereNull('va.assigned_to')
            ->get(['va.vehicle_id', 'r.ulid', 'r.code', 'r.name'])->keyBy('vehicle_id');

        $main = [];
        $vehicles = [];
        $damaged = ['total_quantity' => '0.0000', 'product_lines' => 0];
        $mainTotals = ['total_quantity' => '0.0000', 'product_lines' => 0, 'value' => '0.0000'];

        foreach ($warehouses as $warehouse) {
            $row = $stock->get($warehouse->id);
            $quantity = $row !== null ? (string) $row->total_quantity : '0.0000';
            $lines = $row !== null ? (int) $row->product_lines : 0;
            $value = $row !== null ? (string) $row->total_value : '0.0000';
            $type = (string) $warehouse->warehouse_type;

            if ($type === WarehouseType::Vehicle->value) {
                $byType = ($sheetTotals->get($warehouse->vehicle_id) ?? collect())->pluck('quantity', 'transfer_type');
                $representative = $representatives->get($warehouse->vehicle_id);
                $vehicles[] = [
                    'vehicle' => ['id' => $warehouse->vehicle_ulid, 'code' => $warehouse->vehicle_code, 'registration_number' => $warehouse->registration_number],
                    'warehouse' => ['id' => $warehouse->ulid, 'code' => $warehouse->code, 'name' => $warehouse->name],
                    'sales_representative' => $representative === null ? null : ['id' => $representative->ulid, 'code' => $representative->code, 'name' => $representative->name],
                    'product_lines' => $lines,
                    'remaining_quantity' => $quantity,
                    'loaded_quantity' => $this->quantity($byType['vehicle_load'] ?? 0),
                    'returned_quantity' => $this->quantity($byType['vehicle_unload'] ?? 0),
                    'damaged_quantity' => $this->quantity($byType['vehicle_damage'] ?? 0),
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
            'vehicles' => $vehicles,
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

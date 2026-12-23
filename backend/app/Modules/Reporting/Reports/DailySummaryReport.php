<?php

namespace App\Modules\Reporting\Reports;

use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One business day: posted sales (cash and credit), posted returns and posted customer receipts.
 * Sales are the invoiced totals, before returns. Collections include the automatic receipts of
 * cash sales, so "credit_collections" is the money taken against everything else.
 */
class DailySummaryReport
{
    /**
     * @return array<string, mixed>
     */
    public function generate(string $date, ?int $branchId, ?int $salesRepresentativeId, ?int $receiptRepresentativeId): array
    {
        $scope = fn (Builder $query, ?int $representativeId): Builder => $query
            ->when($branchId !== null, fn (Builder $q) => $q->where('d.branch_id', $branchId))
            ->when($representativeId !== null, fn (Builder $q) => $q->where('d.sales_representative_id', $representativeId));

        $sales = $scope(DB::table('sales_invoices as d'), $salesRepresentativeId)
            ->where('d.status', 'posted')
            ->where('d.invoice_date', $date)
            ->selectRaw('COUNT(*) AS invoice_count, SUM(d.grand_total) AS total')
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'cash' THEN d.grand_total ELSE 0 END) AS cash")
            ->selectRaw("SUM(CASE WHEN d.sale_type = 'credit' THEN d.grand_total ELSE 0 END) AS credit")
            ->first();

        $returns = $scope(DB::table('sales_returns as d'), $salesRepresentativeId)
            ->where('d.status', 'posted')
            ->where('d.return_date', $date)
            ->selectRaw('COUNT(*) AS return_count, SUM(d.grand_total) AS total')
            ->first();

        $receipts = $scope(DB::table('customer_receipts as d'), $receiptRepresentativeId)
            ->where('d.status', 'posted')
            ->where('d.receipt_date', $date);

        $collections = $receipts->clone()
            ->selectRaw('COUNT(*) AS receipt_count, SUM(d.total_amount) AS total')
            ->selectRaw('SUM(CASE WHEN d.cash_sale_invoice_id IS NULL THEN d.total_amount ELSE 0 END) AS credit_collections')
            ->first();

        $methods = $receipts->clone()
            ->join('customer_receipt_payments as p', 'p.customer_receipt_id', '=', 'd.id')
            ->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->groupBy('m.id', 'm.name')
            ->orderBy('m.name')
            ->selectRaw('m.name, SUM(p.amount) AS total')
            ->get()
            ->map(fn (object $row): array => ['name' => $row->name, 'total' => $this->money($row->total)]);

        $cash = $this->cashByCustomer($receipts);

        return [
            'date' => $date,
            'invoice_count' => (int) $sales->invoice_count,
            'total_sales' => $this->money($sales->total),
            'cash_sales' => $this->money($sales->cash),
            'credit_sales' => $this->money($sales->credit),
            'return_count' => (int) $returns->return_count,
            'returns_total' => $this->money($returns->total),
            'receipt_count' => (int) $collections->receipt_count,
            'total_collections' => $this->money($collections->total),
            'credit_collections' => $this->money($collections->credit_collections),
            'collections_by_method' => $methods,
            'cash_collections' => $this->cashSplit($cash),
            'cash_by_customer' => array_map(fn (array $row): array => ['customer' => $row['customer']] + $this->cashSplit([$row]), $cash),
        ];
    }

    /**
     * The cash taken in the day from each customer, largest first, split by what it paid: sales of the same day, or old bills
     * (invoices of earlier days and opening balances). Cash not yet set against a bill is an advance.
     *
     * A receipt is allocated as a whole, not per tender. When one receipt mixes cash with another
     * method, its cash counts towards the same-day sales first, then the old bills.
     *
     * @return list<array{customer: array{id: string, code: string, name: string}, total: BigDecimal, today: BigDecimal, old: BigDecimal}>
     */
    private function cashByCustomer(Builder $receipts): array
    {
        $rows = $receipts->clone()
            ->join('customer_receipt_payments as p', 'p.customer_receipt_id', '=', 'd.id')
            ->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->where('m.method_type', 'cash')
            ->groupBy('d.id', 'd.cash_sale_invoice_id', 'd.opening_allocated_amount', 'c.ulid', 'c.code', 'c.name')
            ->selectRaw('c.ulid, c.code, c.name, d.id, d.cash_sale_invoice_id, d.opening_allocated_amount AS opening, SUM(p.amount) AS cash')
            ->get();

        $allocated = $receipts->clone()
            ->join('customer_receipt_allocations as a', 'a.customer_receipt_id', '=', 'd.id')
            ->join('sales_invoices as i', 'i.id', '=', 'a.sales_invoice_id')
            ->where('a.status', 'active')
            ->groupBy('d.id')
            ->selectRaw('d.id')
            ->selectRaw('SUM(CASE WHEN i.invoice_date >= d.receipt_date THEN a.amount ELSE 0 END) AS today')
            ->selectRaw('SUM(CASE WHEN i.invoice_date < d.receipt_date THEN a.amount ELSE 0 END) AS old')
            ->get()->keyBy('id');

        $customers = [];
        foreach ($rows as $row) {
            $cash = Decimal::money($row->cash);
            $entry = $customers[$row->ulid] ?? [
                'customer' => ['id' => $row->ulid, 'code' => $row->code, 'name' => $row->name],
                'total' => Decimal::money(0), 'today' => Decimal::money(0), 'old' => Decimal::money(0),
            ];
            $entry['total'] = $entry['total']->plus($cash);

            // The automatic receipt of a cash sale belongs to that sale, even after a later return.
            if ($row->cash_sale_invoice_id !== null) {
                $entry['today'] = $entry['today']->plus($cash);
                $customers[$row->ulid] = $entry;

                continue;
            }

            $paid = $allocated->get($row->id);
            $toToday = BigDecimal::min($cash, Decimal::money($paid->today ?? 0));
            $toOld = BigDecimal::min($cash->minus($toToday), Decimal::money($paid->old ?? 0)->plus($row->opening));
            $entry['today'] = $entry['today']->plus($toToday);
            $entry['old'] = $entry['old']->plus($toOld);
            $customers[$row->ulid] = $entry;
        }

        usort($customers, fn (array $a, array $b): int => $b['total']->compareTo($a['total']) ?: strcmp($a['customer']['name'], $b['customer']['name']));

        return $customers;
    }

    /**
     * @param  list<array{customer: array{id: string, code: string, name: string}, total: BigDecimal, today: BigDecimal, old: BigDecimal}>  $rows
     * @return array{total: string, today_sales: string, old_bills: string, advance: string}
     */
    private function cashSplit(array $rows): array
    {
        $total = Decimal::sum(array_column($rows, 'total'));
        $today = Decimal::sum(array_column($rows, 'today'));
        $old = Decimal::sum(array_column($rows, 'old'));

        return [
            'total' => $this->money((string) $total),
            'today_sales' => $this->money((string) $today),
            'old_bills' => $this->money((string) $old),
            'advance' => $this->money((string) $total->minus($today)->minus($old)),
        ];
    }

    private function money(int|string|null $value): string
    {
        return (string) Decimal::money($value);
    }
}

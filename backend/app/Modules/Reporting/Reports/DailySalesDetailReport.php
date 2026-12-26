<?php

namespace App\Modules\Reporting\Reports;

use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything that happened in sales on one business day: invoices with their discounts,
 * collections split into today's invoices and old ones, returns, items sold, the figures of each
 * representative, expenses, and documents of the day that were reversed.
 *
 * Every total is the sum of the rows listed under it. Money is dated by the document date.
 * Collections follow the definition of CollectionFacts: payment lines of posted receipts, without
 * returned cheques.
 */
class DailySalesDetailReport
{
    private const SPLIT = ['today', 'old', 'opening', 'advance'];

    public function __construct(private readonly ItemSalesReport $items) {}

    /**
     * A representative id of zero matches nothing; null means every representative.
     *
     * @param  array{invoices: int|null, receipts: int|null, expenses: int|null}  $representatives  the representative each kind of document is limited to
     * @param  array{invoices: bool, receipts: bool, expenses: bool, costs: bool}  $sees
     * @return array<string, mixed>
     */
    public function generate(string $date, ?int $branchId, array $representatives, array $sees): array
    {
        $invoices = $this->invoices($date, $branchId, $representatives['invoices']);
        $returns = $this->returns($date, $branchId, $representatives['invoices']);
        $receipts = $sees['receipts'] ? $this->receipts($date, $branchId, $representatives['receipts']) : null;

        return [
            'date' => $date,
            'sales' => $this->salesTotals($invoices, $returns, $sees['costs']),
            'collections' => $receipts === null ? null : $this->collectionTotals($receipts),
            'representatives' => $this->byRepresentative($invoices, $returns, $receipts['rows'] ?? []),
            'invoices' => $sees['invoices'] ? $this->invoiceRows($invoices, $date) : null,
            'receipts' => $receipts === null ? null : array_map(fn (array $row): array => $this->receiptRow($row), $receipts['rows']),
            'returns' => $this->returnRows($returns),
            'items' => $this->items->generate([
                'date_from' => $date,
                'date_to' => $date,
                'branch_id' => $branchId,
                'sales_representative_id' => $representatives['invoices'],
            ])['rows'],
            'expenses' => $sees['expenses'] ? $this->expenses($date, $branchId, $representatives['expenses']) : null,
            'reversed' => $this->reversed($date, $branchId, $representatives, $sees['receipts']),
        ];
    }

    private function scope(Builder $query, ?int $branchId, ?int $representativeId): Builder
    {
        return $query
            ->when($branchId !== null, fn (Builder $q) => $q->where('d.branch_id', $branchId))
            ->when($representativeId !== null, fn (Builder $q) => $q->where('d.sales_representative_id', $representativeId));
    }

    /** Documents of one table on the day, aliased "d", with customer and representative names. */
    private function documents(string $table, string $dateColumn, string $status, string $date, ?int $branchId, ?int $representativeId): Builder
    {
        return $this->scope(DB::table("{$table} as d"), $branchId, $representativeId)
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->where('d.status', $status)
            ->where("d.{$dateColumn}", $date)
            ->orderBy('d.id')
            ->selectRaw('d.id, d.ulid, d.sales_representative_id, sr.name AS representative, c.code AS customer_code, c.name AS customer_name');
    }

    /** @return Collection<int, \stdClass> */
    private function invoices(string $date, ?int $branchId, ?int $representativeId): Collection
    {
        return $this->documents('sales_invoices', 'invoice_date', 'posted', $date, $branchId, $representativeId)
            ->addSelect(['d.customer_id', 'd.invoice_number', 'd.sale_type', 'd.gross_total', 'd.line_discount_total', 'd.invoice_discount_amount', 'd.net_total', 'd.tax_total', 'd.grand_total', 'd.cost_total', 'd.balance_due'])
            ->get();
    }

    /** @return Collection<int, \stdClass> */
    private function returns(string $date, ?int $branchId, ?int $representativeId): Collection
    {
        return $this->documents('sales_returns', 'return_date', 'posted', $date, $branchId, $representativeId)
            ->leftJoin('sales_invoices as i', 'i.id', '=', 'd.sales_invoice_id')
            ->addSelect(['d.return_number', 'd.reason', 'd.net_total', 'd.grand_total', 'd.cost_total', 'i.invoice_number', 'i.invoice_date'])
            ->get();
    }

    /**
     * Posted receipts of the day, each split by what it paid:
     *  - today    invoices of the same day
     *  - old      invoices of earlier days
     *  - opening  the balance brought from the previous system
     *  - advance  not set against a bill, or set against an invoice of a later day
     *
     * A receipt is allocated as a whole, not per tender. When it mixes tenders, cash pays
     * today's invoices first, as in DailySummaryReport.
     *
     * @return array{rows: list<array<string, mixed>>, methods: array<string, array<string, BigDecimal>>, pending_cheques: BigDecimal, returned_cheques: BigDecimal}
     */
    private function receipts(string $date, ?int $branchId, ?int $representativeId): array
    {
        $receipts = $this->documents('customer_receipts', 'receipt_date', 'posted', $date, $branchId, $representativeId)
            ->addSelect(['d.receipt_number', 'd.cash_sale_invoice_id', 'd.opening_allocated_amount'])
            ->get();
        $ids = $receipts->pluck('id');

        $tenders = DB::table('customer_receipt_payments as p')
            ->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->leftJoin('cheques as q', 'q.id', '=', 'p.cheque_id')
            ->whereIn('p.customer_receipt_id', $ids)
            ->orderByRaw("CASE WHEN m.method_type = 'cash' THEN 0 ELSE 1 END")
            ->orderBy('p.line_number')
            ->get(['p.customer_receipt_id', 'm.name as method', 'p.amount', 'q.status as cheque_status'])
            ->groupBy('customer_receipt_id');

        $allocations = DB::table('customer_receipt_allocations as a')
            ->join('sales_invoices as i', 'i.id', '=', 'a.sales_invoice_id')
            ->whereIn('a.customer_receipt_id', $ids)
            ->where('a.status', 'active')
            ->orderBy('i.invoice_date')
            ->orderBy('i.id')
            ->get(['a.customer_receipt_id', 'i.invoice_number', 'i.invoice_date', 'a.amount'])
            ->groupBy('customer_receipt_id');

        $rows = [];
        $methods = [];
        $pending = BigDecimal::zero();
        $returned = BigDecimal::zero();

        foreach ($receipts as $receipt) {
            $paid = $allocations->get($receipt->id) ?? collect();
            $open = [
                'today' => Decimal::sum($paid->where('invoice_date', $date)->pluck('amount')),
                'old' => Decimal::sum($paid->where('invoice_date', '<', $date)->pluck('amount')),
                'opening' => Decimal::of($receipt->opening_allocated_amount),
            ];
            $row = $this->emptySplit() + ['total' => BigDecimal::zero(), 'methods' => [], 'receipt' => $receipt, 'against' => $paid];

            foreach ($tenders->get($receipt->id) ?? [] as $tender) {
                $amount = Decimal::of($tender->amount);
                if ($tender->cheque_status === 'returned') {
                    $returned = $returned->plus($amount);

                    continue;
                }
                if ($tender->cheque_status !== null && $tender->cheque_status !== 'cleared') {
                    $pending = $pending->plus($amount);
                }

                // The automatic receipt of a cash sale belongs to that sale, even after a later return.
                $parts = $receipt->cash_sale_invoice_id !== null
                    ? ['today' => $amount] + $this->emptySplit()
                    : $this->take($amount, $open);

                $methods[$tender->method] ??= $this->emptySplit() + ['total' => BigDecimal::zero()];
                foreach ($parts as $key => $part) {
                    $row[$key] = $row[$key]->plus($part);
                    $methods[$tender->method][$key] = $methods[$tender->method][$key]->plus($part);
                }
                $row['total'] = $row['total']->plus($amount);
                $row['methods'][$tender->method] = true;
                $methods[$tender->method]['total'] = $methods[$tender->method]['total']->plus($amount);
            }

            // A receipt whose only cheque was returned brought in nothing.
            if ($row['methods'] !== []) {
                $rows[] = $row;
            }
        }
        ksort($methods);

        return ['rows' => $rows, 'methods' => $methods, 'pending_cheques' => $pending, 'returned_cheques' => $returned];
    }

    /**
     * Splits one tender over what is still open of the receipt's allocations; $open is reduced.
     *
     * @param  array<string, BigDecimal>  $open
     * @return array<string, BigDecimal>
     */
    private function take(BigDecimal $amount, array &$open): array
    {
        $parts = $this->emptySplit();
        foreach ($open as $key => $available) {
            $part = BigDecimal::min($amount, $available);
            $parts[$key] = $part;
            $open[$key] = $available->minus($part);
            $amount = $amount->minus($part);
        }
        $parts['advance'] = $amount;

        return $parts;
    }

    /** @return array<string, BigDecimal> */
    private function emptySplit(): array
    {
        return array_fill_keys(self::SPLIT, BigDecimal::zero());
    }

    /**
     * @param  Collection<int, \stdClass>  $invoices
     * @param  Collection<int, \stdClass>  $returns
     * @return array<string, string|int>
     */
    private function salesTotals(Collection $invoices, Collection $returns, bool $withCost): array
    {
        $sum = fn (Collection $rows, string $column): BigDecimal => Decimal::sum($rows->pluck($column));
        $lineDiscounts = $sum($invoices, 'line_discount_total');
        $invoiceDiscounts = $sum($invoices, 'invoice_discount_amount');
        $total = $sum($invoices, 'grand_total');
        $returned = $sum($returns, 'grand_total');

        $totals = [
            'invoice_count' => $invoices->count(),
            'customer_count' => $invoices->unique('customer_id')->count(),
            'gross_sales' => $this->money($sum($invoices, 'gross_total')),
            'line_discounts' => $this->money($lineDiscounts),
            'invoice_discounts' => $this->money($invoiceDiscounts),
            'discounts' => $this->money($lineDiscounts->plus($invoiceDiscounts)),
            'tax' => $this->money($sum($invoices, 'tax_total')),
            'total_sales' => $this->money($total),
            'cash_sales' => $this->money($sum($invoices->where('sale_type', 'cash'), 'grand_total')),
            'credit_sales' => $this->money($sum($invoices->where('sale_type', 'credit'), 'grand_total')),
            'return_count' => $returns->count(),
            'returns_total' => $this->money($returned),
            'sales_after_returns' => $this->money($total->minus($returned)),
            'balance_due' => $this->money($sum($invoices, 'balance_due')),
        ];

        if ($withCost) {
            $cost = $sum($invoices, 'cost_total')->minus($sum($returns, 'cost_total'));
            $totals['cost'] = $this->money($cost);
            $totals['gross_margin'] = $this->money($sum($invoices, 'net_total')->minus($sum($returns, 'net_total'))->minus($cost));
        }

        return $totals;
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, methods: array<string, array<string, BigDecimal>>, pending_cheques: BigDecimal, returned_cheques: BigDecimal}  $receipts
     * @return array<string, mixed>
     */
    private function collectionTotals(array $receipts): array
    {
        $methods = [];
        foreach ($receipts['methods'] as $name => $amounts) {
            $methods[] = ['name' => (string) $name] + array_map($this->money(...), $amounts);
        }

        $totals = ['receipt_count' => count($receipts['rows'])];
        foreach (['total', ...self::SPLIT] as $key) {
            $totals[$key] = $this->money(Decimal::sum(array_column($receipts['rows'], $key)));
        }

        return $totals + [
            'pending_cheques' => $this->money($receipts['pending_cheques']),
            'returned_cheques' => $this->money($receipts['returned_cheques']),
            'by_method' => $methods,
        ];
    }

    /**
     * Sales by the representative of the invoice, collections by the one of the receipt.
     *
     * @param  Collection<int, \stdClass>  $invoices
     * @param  Collection<int, \stdClass>  $returns
     * @param  list<array<string, mixed>>  $receipts
     * @return list<array<string, string|int|null>>
     */
    private function byRepresentative(Collection $invoices, Collection $returns, array $receipts): array
    {
        $amounts = ['discounts', 'cash_sales', 'credit_sales', 'total_sales', 'returns_total', 'today', 'old', 'opening', 'advance', 'collected'];
        $rows = [];
        $add = function (\stdClass $document, array $values, int $invoiceCount = 0) use (&$rows, $amounts): void {
            $key = (int) $document->sales_representative_id;
            $rows[$key] ??= ['name' => $document->representative, 'invoice_count' => 0] + array_fill_keys($amounts, BigDecimal::zero());
            $rows[$key]['invoice_count'] += $invoiceCount;
            foreach ($values as $name => $value) {
                $rows[$key][$name] = $rows[$key][$name]->plus($value);
            }
        };

        foreach ($invoices as $invoice) {
            $add($invoice, [
                'discounts' => Decimal::of($invoice->line_discount_total)->plus($invoice->invoice_discount_amount),
                $invoice->sale_type === 'cash' ? 'cash_sales' : 'credit_sales' => $invoice->grand_total,
                'total_sales' => $invoice->grand_total,
            ], 1);
        }
        foreach ($returns as $return) {
            $add($return, ['returns_total' => $return->grand_total]);
        }
        foreach ($receipts as $row) {
            $add($row['receipt'], ['today' => $row['today'], 'old' => $row['old'], 'opening' => $row['opening'], 'advance' => $row['advance'], 'collected' => $row['total']]);
        }

        usort($rows, fn (array $a, array $b): int => $b['total_sales']->compareTo($a['total_sales']) ?: strcmp((string) $a['name'], (string) $b['name']));

        return array_map(fn (array $row): array => array_map(
            fn (mixed $value): string|int|null => $value instanceof BigDecimal ? $this->money($value) : $value,
            $row,
        ), $rows);
    }

    /**
     * @param  Collection<int, \stdClass>  $invoices
     * @return list<array<string, string|null>>
     */
    private function invoiceRows(Collection $invoices, string $date): array
    {
        // What was paid on the day itself; balance_due is as it stands now.
        $collected = DB::table('customer_receipt_allocations as a')
            ->join('customer_receipts as r', 'r.id', '=', 'a.customer_receipt_id')
            ->whereIn('a.sales_invoice_id', $invoices->pluck('id'))
            ->where('a.status', 'active')
            ->where('r.status', 'posted')
            ->where('r.receipt_date', $date)
            ->groupBy('a.sales_invoice_id')
            ->selectRaw('a.sales_invoice_id, SUM(a.amount) AS amount')
            ->pluck('amount', 'sales_invoice_id');

        return array_values($invoices->map(fn (\stdClass $d): array => $this->heading($d) + [
            'invoice_number' => $d->invoice_number,
            'sale_type' => $d->sale_type,
            'gross' => $this->money($d->gross_total),
            'discount' => $this->money(Decimal::of($d->line_discount_total)->plus($d->invoice_discount_amount)),
            'tax' => $this->money($d->tax_total),
            'total' => $this->money($d->grand_total),
            'collected_today' => $this->money($collected->get($d->id)),
            'balance_due' => $this->money($d->balance_due),
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function receiptRow(array $row): array
    {
        $amounts = [];
        foreach (['total', ...self::SPLIT] as $key) {
            $amounts[$key] = $this->money($row[$key]);
        }

        return $this->heading($row['receipt']) + [
            'receipt_number' => $row['receipt']->receipt_number,
            'methods' => array_map(strval(...), array_keys($row['methods'])),
            'against' => array_values($row['against']->map(fn (\stdClass $a): array => [
                'invoice_number' => $a->invoice_number,
                'invoice_date' => $a->invoice_date,
                'amount' => $this->money($a->amount),
            ])->all()),
        ] + $amounts;
    }

    /**
     * @param  Collection<int, \stdClass>  $returns
     * @return list<array<string, mixed>>
     */
    private function returnRows(Collection $returns): array
    {
        $items = DB::table('sales_return_items as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->join('units_of_measure as u', 'u.id', '=', 'l.unit_id')
            ->whereIn('l.sales_return_id', $returns->pluck('id'))
            ->orderBy('l.line_number')
            ->get(['l.sales_return_id', 'p.name', 'u.code as unit', 'l.quantity', 'l.stock_condition'])
            ->groupBy('sales_return_id');

        return array_values($returns->map(fn (\stdClass $d): array => $this->heading($d) + [
            'return_number' => $d->return_number,
            'invoice_number' => $d->invoice_number,
            'invoice_date' => $d->invoice_date,
            'reason' => $d->reason,
            'items' => array_values(($items->get($d->id) ?? collect())->map(fn (\stdClass $l): array => [
                'name' => $l->name, 'unit' => $l->unit, 'quantity' => $l->quantity, 'stock_condition' => $l->stock_condition,
            ])->all()),
            'total' => $this->money($d->grand_total),
        ])->all());
    }

    /** @return list<array<string, string|null>> */
    private function expenses(string $date, ?int $branchId, ?int $representativeId): array
    {
        return array_values($this->scope(DB::table('expenses as d'), $branchId, $representativeId)
            ->join('expense_categories as ec', 'ec.id', '=', 'd.expense_category_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->leftJoin('cash_bank_accounts as a', 'a.id', '=', 'd.paid_from_account_id')
            ->where('d.status', 'posted')
            ->where('d.expense_date', $date)
            ->orderBy('d.id')
            ->get(['d.expense_number', 'ec.name as category', 'd.payee_name', 'd.description', 'sr.name as representative', 'a.name as account', 'd.total_amount'])
            ->map(fn (\stdClass $d): array => [
                'expense_number' => $d->expense_number,
                'category' => $d->category,
                'payee' => $d->payee_name,
                'description' => $d->description,
                'representative' => $d->representative,
                'account' => $d->account,
                'total' => $this->money($d->total_amount),
            ])->all());
    }

    /**
     * Documents dated on the day that were reversed since. They are in no total above.
     *
     * @param  array{invoices: int|null, receipts: int|null, expenses: int|null}  $representatives
     * @return list<array<string, string|null>>
     */
    private function reversed(string $date, ?int $branchId, array $representatives, bool $withReceipts): array
    {
        $kinds = [
            ['invoice', 'sales_invoices', 'invoice_date', 'invoice_number', 'grand_total', $representatives['invoices']],
            ['return', 'sales_returns', 'return_date', 'return_number', 'grand_total', $representatives['invoices']],
        ];
        if ($withReceipts) {
            $kinds[] = ['receipt', 'customer_receipts', 'receipt_date', 'receipt_number', 'total_amount', $representatives['receipts']];
        }

        $rows = [];
        foreach ($kinds as [$kind, $table, $dateColumn, $numberColumn, $amountColumn, $representativeId]) {
            $documents = $this->documents($table, $dateColumn, 'reversed', $date, $branchId, $representativeId)
                ->addSelect(["d.{$numberColumn} as number", "d.{$amountColumn} as amount", 'd.reversal_reason'])
                ->get();
            foreach ($documents as $d) {
                $rows[] = $this->heading($d) + ['kind' => $kind, 'number' => $d->number, 'reason' => $d->reversal_reason, 'total' => $this->money($d->amount)];
            }
        }

        return $rows;
    }

    /** @return array{id: string, customer_code: string, customer_name: string, representative: string|null} */
    private function heading(\stdClass $document): array
    {
        return [
            'id' => $document->ulid,
            'customer_code' => $document->customer_code,
            'customer_name' => $document->customer_name,
            'representative' => $document->representative,
        ];
    }

    private function money(BigDecimal|int|string|null $value): string
    {
        return (string) Decimal::money($value);
    }
}

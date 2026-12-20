<?php

namespace App\Modules\Reporting\Analytics\Receivables;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReceivablesAgeingDetailReport extends ReceivableReport
{
    /** bucket => [label, days overdue from, to] */
    public const BUCKETS = [
        'not_due' => ['Not due', null, 0],
        'days_1_30' => ['1-30 days', 1, 30],
        'days_31_60' => ['31-60 days', 31, 60],
        'days_61_90' => ['61-90 days', 61, 90],
        'days_over_90' => ['Over 90 days', 91, null],
    ];

    public function key(): string
    {
        return 'receivables-ageing';
    }

    public function title(): string
    {
        return 'Receivables ageing';
    }

    public function description(): string
    {
        return 'Open invoices by days past their due date. Opening balances have no invoice and are not aged.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('customer_name', 'Customer'),
            Column::text('invoice_number', 'Invoice', link: 'invoice:invoice_id'),
            Column::date('invoice_date', 'Invoice date'),
            Column::date('due_date', 'Due date'),
            Column::money('invoice_amount', 'Invoice amount'),
            Column::money('paid', 'Paid'),
            Column::money('credited', 'Credited'),
            Column::money('outstanding', 'Outstanding'),
            Column::int('days_overdue', 'Days overdue', total: false),
            Column::text('bucket', 'Ageing'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_name', 'invoice_number'];
    }

    public function defaultSort(): ?string
    {
        return '-days_overdue';
    }

    public function query(ReportContext $context): Builder
    {
        $days = 'GREATEST(DATEDIFF(?, i.due_date), 0)';
        $case = 'CASE';
        foreach (self::BUCKETS as [$label, , $to]) {
            $case .= $to === null ? " ELSE '{$label}' END" : " WHEN {$days} <= {$to} THEN '{$label}'";
        }

        return ReceivableFacts::invoices($context)
            ->where('i.balance_due', '>', 0)
            ->selectRaw('c.name AS customer_name, i.ulid AS invoice_id, i.invoice_number, i.invoice_date, i.due_date')
            ->selectRaw('i.grand_total AS invoice_amount, i.amount_paid AS paid, i.amount_credited AS credited, i.balance_due AS outstanding')
            ->selectRaw("{$days} AS days_overdue", [$context->today])
            ->selectRaw("{$case} AS bucket", array_fill(0, substr_count($case, '?'), $context->today));
    }

    /**
     * Outstanding of open invoices in each bucket.
     *
     * @return array<string, string> bucket => amount
     */
    public function buckets(ReportContext $context): array
    {
        $byLabel = DB::query()->fromSub($this->query($context), 'r')
            ->groupBy('r.bucket')
            ->selectRaw('r.bucket, SUM(r.outstanding) AS total')
            ->pluck('total', 'bucket');

        $buckets = [];
        foreach (self::BUCKETS as $key => [$label]) {
            $buckets[$key] = number_format((float) ($byLabel[$label] ?? 0), 2, '.', '');
        }

        return $buckets;
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $cards = [];
        foreach ($this->buckets($context) as $key => $amount) {
            $cards[] = $this->card(self::BUCKETS[$key][0], $amount);
        }

        // Without this, opening balances would make the buckets look like all that is owed.
        $other = DB::query()
            ->fromSub(ReceivableFacts::customers($context)->selectRaw('COALESCE(bal.balance, 0) - COALESCE(o.open_invoices, 0) AS amount'), 'r')
            ->sum('r.amount');
        $cards[] = $this->card('Owed outside open invoices', number_format((float) $other, 2, '.', ''), note: 'Opening balances less unallocated receipts; not aged');

        return $cards;
    }
}

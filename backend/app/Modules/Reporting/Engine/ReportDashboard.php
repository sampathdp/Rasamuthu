<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Analytics\Receivables\ReceivablesAgeingDetailReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * The reports dashboard. Every figure is read from one of the reports, so a card or chart always
 * agrees with the report it links to, and a user only gets what they may open.
 */
class ReportDashboard
{
    /** Longer periods are shown by month only. */
    private const MAX_DAYS = 62;

    private const TOP = 10;

    public function __construct(
        private readonly ReportCatalogue $catalogue,
        private readonly ReportContextFactory $contexts,
        private readonly ReceivablesAgeingDetailReport $ageing,
    ) {}

    /**
     * @return array{period: array{from: string, to: string}|null, cards: list<array<string, mixed>>, charts: list<array<string, mixed>>}
     */
    public function build(Request $request, User $user): array
    {
        $cards = [];
        $charts = [];
        $period = null;
        $trends = [];

        if ([$sales, $context] = $this->open('sales-summary', $request, $user)) {
            $period = ['from' => $context->from(), 'to' => $context->to()];
            $totals = $sales->page($context->with(['group_by' => 'day']), 1, 1, null, null)['totals'];
            $cards[] = $this->card('Net sales', $totals['net_sales'] ?? '0.00', 'money', 'sales-summary', 'Excluding tax, after returns');
            $cards[] = $this->card('Invoices', $totals['invoice_count'] ?? 0, 'int', 'invoice-register');
            $trends['sales'] = $sales;

            foreach ([
                ['representative-sales', 'Sales by representative', 'sales-by-representative', 'representative'],
                ['top-customers', 'Top customers', 'sales-by-customer', 'customer_name'],
                ['top-products', 'Top products', 'sales-by-product', 'product_name'],
            ] as [$key, $title, $report, $label]) {
                $charts[] = $this->ranking($key, $title.' (net, excl. tax)', $report, $label, 'net_sales', $request, $user);
            }
        }

        if ([$collections, $context] = $this->open('collection-summary', $request, $user)) {
            $period = ['from' => $context->from(), 'to' => $context->to()];
            $totals = $collections->page($context->with(['group_by' => 'day']), 1, 1, null, null)['totals'];
            $cards[] = $this->card('Posted collections', $totals['collected'] ?? '0.00', 'money', 'collection-summary', 'Includes uncleared cheques');
            $cards[] = $this->card('Receipts', $totals['receipt_count'] ?? 0, 'int', 'receipt-register');
            $cards[] = $this->card('Uncleared cheques', $totals['pending_cheques'] ?? '0.00', 'money', 'cheques', 'Pending, part of posted collections');
            $cards[] = $this->card('Reversed receipts', $totals['reversed'] ?? '0.00', 'money', 'receipt-reversals', 'Not collections');
            $trends['collections'] = $collections;

            $charts[] = $this->ranking('representative-collections', 'Posted collections by representative', 'collections-by-representative', 'representative', 'collected', $request, $user);
            $charts[] = $this->ranking('payment-methods', 'Posted collections by payment method', 'payment-methods', 'method', 'collected', $request, $user, 'donut');
        }

        if ([$outstanding, $context] = $this->open('customer-outstanding', $request, $user)) {
            $totals = $outstanding->page($context, 1, 1, null, null)['totals'];
            $cards[] = $this->card('Outstanding', $totals['outstanding'] ?? '0.00', 'money', 'customer-outstanding', 'As at today');
            $cards[] = $this->card('Overdue', $totals['overdue'] ?? '0.00', 'money', 'receivables-ageing', 'As at today');

            if ($opened = $this->open('receivables-ageing', $request, $user)) {
                $buckets = $this->ageing->buckets($opened[1]);
                $charts[] = [
                    'key' => 'ageing', 'title' => 'Ageing of open invoices, as at today', 'type' => 'column', 'report' => 'receivables-ageing',
                    'labels' => array_column(ReceivablesAgeingDetailReport::BUCKETS, 0),
                    'series' => [['name' => 'Outstanding', 'data' => array_values($buckets)]],
                ];
            }
        }

        return ['period' => $period, 'cards' => $cards, 'charts' => [...$this->trends($trends, $request, $user), ...$charts]];
    }

    /**
     * Daily and monthly sales against posted collections. Both include tax, so they compare.
     *
     * @param  array<string, Report>  $reports
     * @return list<array<string, mixed>>
     */
    private function trends(array $reports, Request $request, User $user): array
    {
        if ($reports === []) {
            return [];
        }

        $series = [
            'sales' => ['Sales (incl. tax, after returns)', 'total_incl_tax'],
            'collections' => ['Posted collections', 'collected'],
        ];
        $charts = [];
        foreach (['day' => 'Daily trend', 'month' => 'Monthly trend, last 12 months'] as $group => $title) {
            $labels = [];
            $values = [];
            foreach ($reports as $name => $report) {
                $context = $this->contexts->make($report, $request);
                if ($group === 'month') {
                    $context = $context->forPeriod(CarbonImmutable::parse($context->to())->startOfMonth()->subMonths(11)->toDateString(), $context->to());
                } elseif (CarbonImmutable::parse($context->from())->diffInDays(CarbonImmutable::parse($context->to())) > self::MAX_DAYS) {
                    continue;
                }

                foreach ($report->page($context->with(['group_by' => $group]), 1, 400, 'group_label', null)['rows'] as $row) {
                    $labels[$row['group_label']] = true;
                    $values[$name][$row['group_label']] = $row[$series[$name][1]];
                }
            }

            ksort($labels);
            if ($labels === []) {
                continue;
            }
            $charts[] = [
                'key' => "trend-{$group}", 'title' => $title, 'type' => 'column', 'report' => null,
                'labels' => array_map(strval(...), array_keys($labels)),
                'series' => array_map(fn (string $name): array => [
                    'name' => $series[$name][0],
                    'data' => array_map(fn (int|string $label): string => (string) ($values[$name][$label] ?? '0.00'), array_keys($labels)),
                ], array_keys($reports)),
            ];
        }

        return $charts;
    }

    /** @return array<string, mixed> */
    private function ranking(string $key, string $title, string $reportKey, string $label, string $measure, Request $request, User $user, string $type = 'bar'): array
    {
        $rows = [];
        if ($opened = $this->open($reportKey, $request, $user)) {
            [$report, $context] = $opened;
            $rows = $report->page($context, 1, self::TOP, "-{$measure}", null)['rows'];
        }

        return [
            'key' => $key, 'title' => $title, 'type' => $type, 'report' => $reportKey,
            'labels' => array_column($rows, $label),
            'series' => [['name' => $title, 'data' => array_column($rows, $measure)]],
        ];
    }

    /** @return array{0: Report, 1: ReportContext}|null null when the user may not open the report */
    private function open(string $key, Request $request, User $user): ?array
    {
        $report = $this->catalogue->find($key);

        return $report !== null && $this->catalogue->allows($report, $user)
            ? [$report, $this->contexts->make($report, $request)]
            : null;
    }

    /** @return array<string, mixed> */
    private function card(string $label, string|int $value, string $type, string $report, ?string $note = null): array
    {
        return ['label' => $label, 'value' => $value, 'type' => $type, 'report' => $report] + ($note === null ? [] : ['note' => $note]);
    }
}

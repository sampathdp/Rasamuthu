<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;

class DailyCollectionsReport extends CollectionReport
{
    public function key(): string
    {
        return 'daily-collections';
    }

    public function title(): string
    {
        return 'Daily collections';
    }

    public function description(): string
    {
        return 'Posted collections of each day by representative, branch, payment method and account.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::date('receipt_date', 'Date'),
            Column::text('representative', 'Representative'),
            Column::text('branch', 'Branch'),
            Column::text('method', 'Method'),
            Column::text('account', 'Account'),
            Column::int('receipt_count', 'Receipts', total: false),
            Column::money('collected', 'Posted collections'),
            Column::money('pending_cheques', 'Of which uncleared cheques'),
        ];
    }

    public function searchable(): array
    {
        return ['representative', 'method', 'account'];
    }

    public function defaultSort(): ?string
    {
        return '-receipt_date';
    }

    public function query(ReportContext $context): Builder
    {
        return CollectionFacts::selectMeasures(CollectionFacts::filtered($context))
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'd.sales_representative_id')
            ->join('branches as b', 'b.id', '=', 'd.branch_id')
            ->join('payment_methods as m', 'm.id', '=', 'd.payment_method_id')
            ->join('cash_bank_accounts as a', 'a.id', '=', 'd.cash_bank_account_id')
            ->whereIn('d.state', ['posted', 'pending'])
            ->groupBy('d.receipt_date', 'd.sales_representative_id', 'sr.name', 'd.branch_id', 'b.name', 'd.payment_method_id', 'm.name', 'd.cash_bank_account_id', 'a.name')
            ->selectRaw("d.receipt_date, COALESCE(sr.name, 'Not assigned') AS representative, b.name AS branch, m.name AS method, a.name AS account");
    }
}

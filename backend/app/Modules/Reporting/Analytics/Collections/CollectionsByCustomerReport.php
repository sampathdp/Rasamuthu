<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CollectionsByCustomerReport extends CollectionReport
{
    public function key(): string
    {
        return 'collections-by-customer';
    }

    public function title(): string
    {
        return 'Customer-wise collections';
    }

    public function description(): string
    {
        return 'Receipts of each customer in the period, with what the customer owes today.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('customer_code', 'Code'),
            Column::text('customer_name', 'Customer'),
            Column::int('receipt_count', 'Receipts'),
            Column::money('cash', 'Cash'),
            Column::money('cheque', 'Cheques'),
            Column::money('bank', 'Bank'),
            Column::money('other', 'Other'),
            Column::money('collected', 'Posted collections'),
            Column::date('last_receipt_date', 'Last receipt in period'),
            Column::money('outstanding', 'Outstanding today'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_code', 'customer_name'];
    }

    public function defaultSort(): ?string
    {
        return '-collected';
    }

    public function query(ReportContext $context): Builder
    {
        $balances = DB::table('customer_ledger_entries')
            ->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(debit - credit) AS balance');

        return CollectionFacts::selectMeasures(CollectionFacts::filtered($context))
            ->leftJoinSub($balances, 'bal', 'bal.customer_id', '=', 'd.customer_id')
            ->groupBy('c.id', 'c.code', 'c.name', 'bal.balance')
            ->selectRaw('c.code AS customer_code, c.name AS customer_name, COALESCE(bal.balance, 0) AS outstanding');
    }
}

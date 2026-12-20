<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PaymentMethodReport extends CollectionReport
{
    public function key(): string
    {
        return 'payment-methods';
    }

    public function title(): string
    {
        return 'Payment method analysis';
    }

    public function description(): string
    {
        return 'Posted collections by the payment methods set up in the system.';
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('method', 'Method'),
            Column::int('receipt_count', 'Receipts', total: false),
            Column::money('collected', 'Posted collections'),
            Column::percent('share', 'Share %'),
            Column::money('pending_cheques', 'Of which uncleared cheques'),
            Column::money('returned_cheques', 'Returned cheques'),
            Column::money('reversed', 'Reversed'),
        ];
    }

    public function defaultSort(): ?string
    {
        return '-collected';
    }

    public function query(ReportContext $context): Builder
    {
        $methods = CollectionFacts::selectMeasures(CollectionFacts::filtered($context))
            ->join('payment_methods as m', 'm.id', '=', 'd.payment_method_id')
            ->groupBy('d.payment_method_id', 'm.name')
            ->selectRaw('m.name AS method');

        return DB::query()->fromSub($methods, 'x')
            ->selectRaw('x.method, x.receipt_count, x.collected, x.pending_cheques, x.returned_cheques, x.reversed')
            ->selectRaw('100 * x.collected / NULLIF(SUM(x.collected) OVER (), 0) AS share');
    }
}

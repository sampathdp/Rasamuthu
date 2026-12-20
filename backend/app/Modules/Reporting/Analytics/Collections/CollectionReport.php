<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;

/** What the collection reports share: who may see them, the filters and the KPI cards. */
abstract class CollectionReport extends QueryReport
{
    public function group(): string
    {
        return 'collections';
    }

    public function dateBasis(): string
    {
        return 'Receipt date.';
    }

    public function permissions(): array
    {
        return ['collections.receipts.view'];
    }

    public function scope(): ?string
    {
        return 'receipts';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'sales_route_id', 'customer_id', 'customer_category_id', 'payment_method_id', 'cash_bank_account_id'];
    }

    /**
     * The money columns most collection reports show.
     *
     * @return list<Column>
     */
    protected function measureColumns(): array
    {
        return [
            Column::int('receipt_count', 'Receipts'),
            Column::money('cash', 'Cash'),
            Column::money('cheque', 'Cheques'),
            Column::money('bank', 'Bank'),
            Column::money('other', 'Other'),
            Column::money('collected', 'Posted collections'),
            Column::money('pending_cheques', 'Of which uncleared cheques'),
            Column::money('returned_cheques', 'Returned cheques'),
            Column::money('reversed', 'Reversed'),
        ];
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $sums = CollectionFacts::totals($context);

        return [
            $this->card('Receipts recorded', $sums['recorded'], note: 'Including returned and reversed'),
            $this->card('Posted collections', $sums['collected'], note: $sums['receipt_count'].' receipts'),
            $this->card('Cash', $sums['cash']),
            $this->card('Cheques', $sums['cheque']),
            $this->card('Bank transfer / deposit', $sums['bank']),
            $this->card('Other methods', $sums['other']),
            $this->card('Uncleared cheques', $sums['pending_cheques'], note: 'Part of posted collections'),
            $this->card('Returned cheques', $sums['returned_cheques'], note: 'Not collections'),
            $this->card('Reversed receipts', $sums['reversed'], note: 'Not collections'),
        ];
    }
}

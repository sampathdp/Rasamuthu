<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class UnallocatedReceiptsReport extends CollectionReport
{
    public function key(): string
    {
        return 'unallocated-receipts';
    }

    public function title(): string
    {
        return 'Unallocated receipts';
    }

    public function description(): string
    {
        return 'Posted money not applied to any invoice: advances and payments of opening balances.';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'sales_route_id', 'customer_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('customer_name', 'Customer'),
            Column::text('receipt_number', 'Receipt', link: 'receipt:receipt_id'),
            Column::date('receipt_date', 'Date'),
            Column::money('amount', 'Receipt amount'),
            Column::money('allocated', 'Allocated'),
            Column::money('unallocated', 'Unallocated'),
        ];
    }

    public function searchable(): array
    {
        return ['customer_name', 'receipt_number'];
    }

    public function defaultSort(): ?string
    {
        return 'receipt_date';
    }

    public function query(ReportContext $context): Builder
    {
        $query = DB::table('customer_receipts as d')
            ->join('customers as c', 'c.id', '=', 'd.customer_id')
            ->where('d.status', 'posted')
            ->where('d.unallocated_amount', '>', 0)
            ->whereBetween('d.receipt_date', [$context->from(), $context->to()])
            ->selectRaw('c.name AS customer_name, d.ulid AS receipt_id, d.receipt_number, d.receipt_date')
            ->selectRaw('d.total_amount AS amount, d.allocated_amount AS allocated, d.unallocated_amount AS unallocated');

        return $context->constrain($query, [
            'branch_id' => 'd.branch_id',
            'sales_representative_id' => 'd.sales_representative_id',
            'sales_route_id' => 'c.sales_route_id',
            'customer_id' => 'd.customer_id',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Receipts', $rowCount, 'int'),
            $this->card('Unallocated', $totals['unallocated'] ?? '0.00'),
        ];
    }
}

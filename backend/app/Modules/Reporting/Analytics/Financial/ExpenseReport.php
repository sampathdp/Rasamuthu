<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\QueryReport;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ExpenseReport extends QueryReport
{
    public function key(): string
    {
        return 'expenses';
    }

    public function group(): string
    {
        return 'financial';
    }

    public function title(): string
    {
        return 'Expense report';
    }

    public function description(): string
    {
        return 'Posted expense vouchers. For every expense in the accounts use Profit and loss.';
    }

    public function dateBasis(): string
    {
        return 'Expense date.';
    }

    public function permissions(): array
    {
        return ['expenses.view'];
    }

    public function scope(): ?string
    {
        return 'expenses';
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'sales_representative_id', 'cash_bank_account_id'];
    }

    public function columns(ReportContext $context): array
    {
        return [
            Column::text('expense_number', 'Expense'),
            Column::date('expense_date', 'Date'),
            Column::text('category', 'Category'),
            Column::text('payee', 'Payee'),
            Column::text('description', 'Description'),
            Column::text('branch', 'Branch'),
            Column::text('representative', 'Representative'),
            Column::text('account', 'Paid from'),
            Column::money('net_amount', 'Net'),
            Column::money('tax_amount', 'Tax'),
            Column::money('total_amount', 'Total'),
        ];
    }

    public function searchable(): array
    {
        return ['expense_number', 'category', 'payee', 'description'];
    }

    public function defaultSort(): ?string
    {
        return '-expense_date';
    }

    public function query(ReportContext $context): Builder
    {
        $query = DB::table('expenses as e')
            ->join('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->join('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('sales_representatives as sr', 'sr.id', '=', 'e.sales_representative_id')
            ->leftJoin('cash_bank_accounts as a', 'a.id', '=', 'e.paid_from_account_id')
            ->where('e.status', 'posted')
            ->whereBetween('e.expense_date', [$context->from(), $context->to()])
            ->selectRaw('e.expense_number, e.expense_date, ec.name AS category, e.payee_name AS payee, e.description, b.name AS branch')
            ->selectRaw('sr.name AS representative, a.name AS account, e.net_amount, e.tax_amount, e.total_amount');

        return $context->constrain($query, [
            'branch_id' => 'e.branch_id',
            'sales_representative_id' => 'e.sales_representative_id',
            'cash_bank_account_id' => 'e.paid_from_account_id',
        ]);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        return [
            $this->card('Expenses', $rowCount, 'int'),
            $this->card('Net', $totals['net_amount'] ?? '0.00'),
            $this->card('Tax', $totals['tax_amount'] ?? '0.00'),
            $this->card('Total', $totals['total_amount'] ?? '0.00'),
        ];
    }
}

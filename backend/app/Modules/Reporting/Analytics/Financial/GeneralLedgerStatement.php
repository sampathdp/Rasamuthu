<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Reports\GeneralLedgerReport;
use App\Modules\Reporting\Engine\Column;
use App\Modules\Reporting\Engine\Report;
use App\Modules\Reporting\Engine\ReportContext;

/** One account's ledger. The accounting report pages it, so running balances stay correct. */
class GeneralLedgerStatement extends Report
{
    public function __construct(private readonly GeneralLedgerReport $ledger) {}

    public function key(): string
    {
        return 'general-ledger';
    }

    public function group(): string
    {
        return 'financial';
    }

    public function title(): string
    {
        return 'General ledger';
    }

    public function description(): string
    {
        return 'Every posted line of one account with its running balance. Choose an account.';
    }

    public function dateBasis(): string
    {
        return 'Accounting date of posted journals.';
    }

    public function permissions(): array
    {
        return ['accounting.reports.view'];
    }

    public function filters(): array
    {
        return ['period', 'branch_id', 'account_code'];
    }

    public function columns(ReportContext $context): array
    {
        return array_map(fn (Column $column): Column => $column->unsortable(), [
            Column::date('entry_date', 'Date'),
            Column::text('entry_number', 'Journal'),
            Column::text('journal_source', 'Source'),
            Column::text('source_reference', 'Reference'),
            Column::text('description', 'Description'),
            Column::money('debit', 'Debit'),
            Column::money('credit', 'Credit'),
            Column::money('running_balance', 'Balance', total: false),
        ]);
    }

    public function page(ReportContext $context, int $page, int $perPage, ?string $sort, ?string $search): array
    {
        $ledger = $this->ledger($context, $page, $perPage);

        return [
            'rows' => $ledger['lines'] ?? [],
            'total' => $ledger['pagination']['total'] ?? 0,
            'totals' => ['debit' => $ledger['total_debit'] ?? '0.00', 'credit' => $ledger['total_credit'] ?? '0.00'],
        ];
    }

    public function each(ReportContext $context, ?string $sort, ?string $search): iterable
    {
        $page = 1;
        do {
            $ledger = $this->ledger($context, $page, 1000);
            yield from $ledger['lines'] ?? [];
        } while ($ledger !== null && $page++ * 1000 < $ledger['pagination']['total']);
    }

    public function summary(ReportContext $context, array $totals, int $rowCount): array
    {
        $ledger = $this->ledger($context, 1, 1);
        if ($ledger === null) {
            return [];
        }

        return [
            $this->card('Opening balance', $ledger['opening_balance']),
            $this->card('Debits', $ledger['total_debit']),
            $this->card('Credits', $ledger['total_credit']),
            $this->card('Closing balance', $ledger['closing_balance'], note: "Normal balance: {$ledger['account']['normal_balance']}"),
        ];
    }

    /** @return array<string, mixed>|null null until an account is chosen */
    private function ledger(ReportContext $context, int $page, int $perPage): ?array
    {
        $code = $context->get('account_code');
        if ($code === null) {
            return null;
        }

        return $this->ledger->generate(Account::query()->where('code', $code)->firstOrFail(), $context->from(), $context->to(), $context->branchId, $page, $perPage);
    }
}

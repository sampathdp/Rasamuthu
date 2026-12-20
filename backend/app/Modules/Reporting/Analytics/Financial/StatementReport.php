<?php

namespace App\Modules\Reporting\Analytics\Financial;

use App\Modules\Reporting\Engine\RowsReport;

/**
 * A financial statement. The figures come from the accounting module's own report classes, which
 * read posted journal lines only; nothing is calculated again here.
 */
abstract class StatementReport extends RowsReport
{
    public function group(): string
    {
        return 'financial';
    }

    public function permissions(): array
    {
        return ['accounting.reports.view'];
    }

    public function filters(): array
    {
        return ['period', 'branch_id'];
    }

    public function dateBasis(): string
    {
        return 'Accounting date of posted journals.';
    }
}

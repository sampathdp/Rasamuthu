<?php

namespace App\Modules\Accounting\Enums;

/**
 * draft -> posted -> reversed. "reversed" entries remain part of the ledger; their effect is
 * cancelled by the linked reversal entry, so both appear in reports.
 */
enum JournalStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Reversed = 'reversed';

    /** @return list<string> statuses that affect ledger balances */
    public static function ledgerStatuses(): array
    {
        return [self::Posted->value, self::Reversed->value];
    }
}

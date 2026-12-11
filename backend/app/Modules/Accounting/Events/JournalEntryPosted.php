<?php

namespace App\Modules\Accounting\Events;

use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised after a journal entry is posted and the transaction has committed.
 */
class JournalEntryPosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly JournalEntry $journalEntry) {}
}

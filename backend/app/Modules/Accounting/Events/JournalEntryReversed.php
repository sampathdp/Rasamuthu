<?php

namespace App\Modules\Accounting\Events;

use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class JournalEntryReversed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly JournalEntry $original,
        public readonly JournalEntry $reversal,
    ) {}
}

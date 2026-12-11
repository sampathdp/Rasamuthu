<?php

namespace App\Modules\Accounting\Data;

use App\Modules\Accounting\Enums\JournalSource;

/**
 * Everything the posting service needs to create a journal entry.
 *
 * (sourceType, sourceId, sourceEvent) identifies the business event; the database enforces
 * that one business event produces at most one journal entry.
 */
final readonly class JournalEntryData
{
    /**
     * @param  list<JournalLineData>  $lines
     */
    public function __construct(
        public int $branchId,
        public string $entryDate,
        public JournalSource $source,
        public string $narration,
        public array $lines,
        public ?string $sourceType = null,
        public ?int $sourceId = null,
        public ?string $sourceEvent = null,
        public ?string $sourceReference = null,
    ) {}
}

<?php

namespace App\Modules\MobileSync\Data;

/**
 * Server acknowledgement for one applied mobile transaction.
 */
final readonly class SyncResult
{
    public function __construct(
        public string $entityType,
        public ?int $entityId,
        public ?string $reference,
        public ?string $publicId = null,
    ) {}
}

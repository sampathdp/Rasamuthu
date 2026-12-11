<?php

namespace App\Modules\MobileSync\Enums;

/**
 * processed  - applied now; server_reference returned.
 * duplicate  - already applied earlier (retry); original server_reference returned.
 * rejected   - permanently refused (validation/business rule); the client must fix the data.
 * failed     - unexpected server error; safe to retry with the same client_transaction_id.
 */
enum SyncItemStatus: string
{
    case Pending = 'pending';
    case Processed = 'processed';
    case Duplicate = 'duplicate';
    case Rejected = 'rejected';
    case Failed = 'failed';
}

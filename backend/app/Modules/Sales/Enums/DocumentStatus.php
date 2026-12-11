<?php

namespace App\Modules\Sales\Enums;

/**
 * Lifecycle shared by financial documents (invoices, receipts, returns, expenses).
 * Posted documents are never edited or deleted; they are reversed.
 */
enum DocumentStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';
}

<?php

namespace App\Modules\MasterData\Enums;

/**
 * Lifecycle of master records that use a "status" column (products, customers, suppliers,
 * vehicles, sales representatives). Stored as varchar (ADR-0004). Services such as
 * SalesInvoiceService compare against the raw "active" value, so the column is not cast.
 */
enum MasterDataStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
}

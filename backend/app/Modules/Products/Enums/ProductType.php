<?php

namespace App\Modules\Products\Enums;

/**
 * One product master for every stocked item so Phase 2 manufacturing (BOM, packing) uses the
 * same inventory ledger as sales and purchasing.
 */
enum ProductType: string
{
    case RawMaterial = 'raw_material';
    case PackagingMaterial = 'packaging_material';
    case SemiFinished = 'semi_finished';
    case FinishedGood = 'finished_good';
    case TradingGood = 'trading_good';
    case Consumable = 'consumable';
    case Service = 'service';
}

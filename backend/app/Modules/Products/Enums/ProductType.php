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

    /**
     * Types bought from suppliers on a GRN. The company manufactures what it sells, so
     * finished and semi-finished goods enter stock through production, never a GRN.
     *
     * @return list<self>
     */
    public static function receivableOnGrn(): array
    {
        return [self::RawMaterial, self::PackagingMaterial];
    }

    /**
     * Types the company makes. Production entries receive these into stock.
     *
     * @return list<self>
     */
    public static function producible(): array
    {
        return [self::FinishedGood, self::SemiFinished];
    }

    public function isProducible(): bool
    {
        return in_array($this, self::producible(), true);
    }

    public function isReceivableOnGrn(): bool
    {
        return in_array($this, self::receivableOnGrn(), true);
    }
}

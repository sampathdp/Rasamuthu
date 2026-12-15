<?php

namespace App\Modules\Warehouses\Enums;

enum WarehouseType: string
{
    case General = 'general';
    case RawMaterial = 'raw_material';
    case WorkInProgress = 'work_in_progress';
    case Packing = 'packing';
    case FinishedGoods = 'finished_goods';
    case Damaged = 'damaged';
    case Returns = 'returns';
    case Representative = 'representative';

    /**
     * Warehouses that may receive purchased materials on a GRN.
     *
     * @return list<self>
     */
    public static function receivesPurchases(): array
    {
        return [self::General, self::RawMaterial];
    }

    /**
     * Warehouses that may receive production output.
     *
     * @return list<self>
     */
    public static function receivesProduction(): array
    {
        return [self::General, self::FinishedGoods, self::Packing, self::WorkInProgress];
    }

    public function canReceiveProduction(): bool
    {
        return in_array($this, self::receivesProduction(), true);
    }

    public function canReceivePurchases(): bool
    {
        return in_array($this, self::receivesPurchases(), true);
    }
}

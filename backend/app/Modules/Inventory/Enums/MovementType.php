<?php

namespace App\Modules\Inventory\Enums;

/**
 * Every reason stock can change. The sign of stock_movements.quantity gives the direction;
 * this enum documents the expected direction and is used for reporting.
 */
enum MovementType: string
{
    case OpeningStock = 'opening_stock';
    case PurchaseReceipt = 'purchase_receipt';
    case PurchaseReturn = 'purchase_return';
    case SalesIssue = 'sales_issue';
    case SalesReturn = 'sales_return';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case CountGain = 'count_gain';
    case CountLoss = 'count_loss';
    case DamageWriteOff = 'damage_write_off';
    case ProductionIssue = 'production_issue';
    case ProductionReceipt = 'production_receipt';
    case ProductionWastage = 'production_wastage';
    case Reversal = 'reversal';

    public function isInbound(): ?bool
    {
        return match ($this) {
            self::OpeningStock, self::PurchaseReceipt, self::SalesReturn, self::TransferIn, self::AdjustmentIn,
            self::CountGain, self::ProductionReceipt => true,
            self::PurchaseReturn, self::SalesIssue, self::TransferOut, self::AdjustmentOut, self::CountLoss,
            self::DamageWriteOff, self::ProductionIssue, self::ProductionWastage => false,
            self::Reversal => null,
        };
    }
}

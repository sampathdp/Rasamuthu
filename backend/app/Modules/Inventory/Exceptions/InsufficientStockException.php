<?php

namespace App\Modules\Inventory\Exceptions;

use App\Modules\Core\Exceptions\BusinessRuleException;

class InsufficientStockException extends BusinessRuleException
{
    public static function for(string $productCode, string $warehouseCode, string $available, string $requested): self
    {
        return new self(
            'INSUFFICIENT_STOCK',
            "Insufficient stock of {$productCode} in {$warehouseCode}: available {$available}, requested {$requested}.",
            ['product' => $productCode, 'warehouse' => $warehouseCode, 'available' => $available, 'requested' => $requested],
        );
    }
}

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
    case Vehicle = 'vehicle';
}

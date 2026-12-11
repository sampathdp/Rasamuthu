<?php

namespace App\Modules\Sales\Enums;

enum SaleType: string
{
    case Cash = 'cash';
    case Credit = 'credit';
}

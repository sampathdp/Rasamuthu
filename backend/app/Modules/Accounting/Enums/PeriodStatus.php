<?php

namespace App\Modules\Accounting\Enums;

enum PeriodStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}

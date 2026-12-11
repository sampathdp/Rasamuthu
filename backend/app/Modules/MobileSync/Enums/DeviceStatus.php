<?php

namespace App\Modules\MobileSync\Enums;

enum DeviceStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Blocked = 'blocked';
    case Retired = 'retired';
}

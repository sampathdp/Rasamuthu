<?php

use App\Modules\AccessControl\Providers\AccessControlServiceProvider;
use App\Modules\Core\Providers\CoreServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\ModulesServiceProvider;

return [
    CoreServiceProvider::class,
    AccessControlServiceProvider::class,
    ModulesServiceProvider::class,
    AppServiceProvider::class,
];

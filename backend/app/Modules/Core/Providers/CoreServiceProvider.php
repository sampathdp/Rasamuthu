<?php

namespace App\Modules\Core\Providers;

use App\Modules\Core\Database\SchemaMacros;
use Illuminate\Support\ServiceProvider;

class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SchemaMacros::register();
    }
}

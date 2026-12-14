<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Route codes follow the route's place names (e.g. THANAMALWILA-LUNUGAMWEHARA-ALIPANCHA), which
 * run past 20 characters. The code stays unique; only its length grows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_routes', function (Blueprint $table) {
            $table->string('code', 50)->change();
        });
    }

    public function down(): void
    {
        Schema::table('sales_routes', function (Blueprint $table) {
            $table->string('code', 20)->change();
        });
    }
};

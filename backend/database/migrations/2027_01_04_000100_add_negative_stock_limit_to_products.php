<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How far a sales invoice may take a product below zero, in its base unit. What is billed beyond
 * the stock held sits in a layer with a negative remaining quantity until stock arrives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('negative_stock_limit', 18, 4)->default(100)->after('reorder_quantity');
        });

        if (DatabaseGuards::supported()) {
            DB::statement('ALTER TABLE `stock_layers` DROP CONSTRAINT `chk_stock_layers_remaining`');
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('negative_stock_limit');
        });
        DatabaseGuards::addCheck('stock_layers', 'chk_stock_layers_remaining', 'remaining_quantity >= 0');
    }
};

<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sale prices of one production batch: one price per price list, per unit the line was entered in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_entry_item_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_entry_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('price_list_id')->constrained()->restrictOnDelete();
            $table->unitPrice('price');
            $table->timestamps();

            $table->unique(['production_entry_item_id', 'price_list_id'], 'uq_production_entry_item_prices');
        });
        DatabaseGuards::addCheck('production_entry_item_prices', 'chk_production_entry_item_prices_non_negative', 'price >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('production_entry_item_prices');
    }
};

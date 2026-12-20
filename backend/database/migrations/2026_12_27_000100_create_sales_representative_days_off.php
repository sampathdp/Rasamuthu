<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dates on which a representative is not working, so their location is not tracked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_representative_days_off', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_representative_id')->constrained()->cascadeOnDelete();
            $table->date('off_date');
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['sales_representative_id', 'off_date'], 'rep_days_off_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_representative_days_off');
    }
};

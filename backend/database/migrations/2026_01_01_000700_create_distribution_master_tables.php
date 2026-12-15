<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distribution master data: sales representatives and sales routes.
 *
 * A representative carries stock in their own warehouse (type "representative"); there is no
 * vehicle master data.
 *
 * Phase 3 will add sales_representatives.employee_id once the employees table exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('sales_representatives', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('nic_number', 20)->nullable()->unique();
            $table->string('phone', 30)->nullable();
            $table->date('joined_on')->nullable();
            $table->amount('cash_holding_limit');
            $table->string('status', 20)->default('active');
            $table->userStamps();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_representatives');
        Schema::dropIfExists('sales_routes');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice numbers reserved for one sales representative's phone, so invoices can be numbered and
 * printed with no connection. Each representative has their own running sequence per year
 * (INV-<rep code>-<year>-<number>); a block is a range of that sequence handed to the phone.
 * The server accepts an offline invoice only when its number lies inside a block issued to that
 * representative. Numbers are never reused: an unused number is simply a gap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_number_blocks', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('sales_representative_id')->constrained('sales_representatives')->restrictOnDelete();
            $table->foreignId('mobile_device_id')->constrained('mobile_devices')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('prefix', 30);
            $table->unsignedTinyInteger('padding')->default(6);
            $table->unsignedBigInteger('start_number');
            $table->unsignedBigInteger('end_number');
            $table->timestamp('allocated_at');
            $table->timestamps();

            $table->unique(['sales_representative_id', 'year', 'start_number'], 'uq_invoice_number_blocks_range');
            $table->index(['sales_representative_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_number_blocks');
    }
};

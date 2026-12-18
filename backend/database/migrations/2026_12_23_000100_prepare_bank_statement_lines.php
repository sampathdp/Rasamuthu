<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imported bank statement lines. A statement line belongs to one reconciliation and, once
 * matched, points at the ledger line it corresponds to (which is then ticked). amount is
 * signed from the account's point of view: money in is positive, money out is negative.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_reconciliation_id')->constrained()->cascadeOnDelete();
            $table->date('line_date');
            $table->string('description', 500)->nullable();
            $table->string('reference', 100)->nullable();
            $table->decimal('amount', 18, 2);
            $table->foreignId('journal_entry_line_id')->nullable()->unique()->constrained('journal_entry_lines')->restrictOnDelete();
            $table->string('match_method', 10)->nullable();
            $table->timestamps();

            $table->index(['bank_reconciliation_id', 'line_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
    }
};

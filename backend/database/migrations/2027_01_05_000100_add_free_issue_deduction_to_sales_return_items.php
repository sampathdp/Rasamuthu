<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The value taken off a return line because the customer keeps free goods the remaining
 * purchase no longer earns; negative when it is given back. Already part of the line amounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->decimal('free_issue_deduction', 18, 2)->default(0)->after('line_total');
        });
    }

    public function down(): void
    {
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->dropColumn('free_issue_deduction');
        });
    }
};

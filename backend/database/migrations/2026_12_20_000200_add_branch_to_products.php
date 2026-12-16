<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A product belongs to one branch. A null branch means the product is shared by all branches.
 * Existing products are given to the head office branch (the only branch with data so far).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('branch_id')->nullable()->after('ulid')->constrained()->restrictOnDelete();
        });

        $branchId = DB::table('branches')->whereNull('deleted_at')->orderByDesc('is_head_office')->orderBy('id')->value('id');
        if ($branchId !== null) {
            DB::table('products')->update(['branch_id' => $branchId]);
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};

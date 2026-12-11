<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 2.1: gives the master-data reference tables a public ULID so web write APIs can
 * reference them without exposing internal integer ids (ADR-0002), and adds the description
 * columns the category and unit APIs need.
 *
 * Existing rows are backfilled before the column becomes NOT NULL + UNIQUE.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'product_categories',
        'units_of_measure',
        'tax_categories',
        'customer_categories',
        'payment_terms',
        'price_lists',
        'sales_routes',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->char('ulid', 26)->nullable()->after('id');
            });

            DB::table($tableName)->whereNull('ulid')->orderBy('id')->pluck('id')->each(
                fn (int $id) => DB::table($tableName)->where('id', $id)->update(['ulid' => (string) Str::ulid()]),
            );

            Schema::table($tableName, function (Blueprint $table) {
                $table->char('ulid', 26)->nullable(false)->change();
                $table->unique('ulid');
            });
        }

        Schema::table('product_categories', function (Blueprint $table) {
            $table->string('description', 500)->nullable()->after('name');
        });

        Schema::table('units_of_measure', function (Blueprint $table) {
            $table->string('description', 500)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('units_of_measure', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::table('product_categories', fn (Blueprint $table) => $table->dropColumn('description'));

        foreach (array_reverse(self::TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropUnique("{$tableName}_ulid_unique");
                $table->dropColumn('ulid');
            });
        }
    }
};

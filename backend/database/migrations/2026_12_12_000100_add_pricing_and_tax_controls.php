<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 2.2: pricing and tax configuration controls.
 *
 * - product_prices, tax_types, tax_rates get a public ULID (ADR-0002) for the maintenance APIs.
 * - product_prices.is_active: price records can be deactivated instead of deleted.
 * - tax_rates.approved_at: maker-checker approval. NULL means pending; the calculator only uses
 *   approved rates. Rows that exist before this migration are backfilled as approved so the
 *   migration never changes how tax is calculated on an existing database.
 * - tax_categories.requires_tax_rate: when true, a calculation for the category fails if no
 *   approved rate is in effect instead of silently producing zero tax. Defaults to false
 *   (Phase 1 behaviour) until the business marks its taxable categories.
 * - discount_limits: configurable maximum discounts (validation only; never applied
 *   automatically). No rows are seeded.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const PUBLIC_ID_TABLES = ['product_prices', 'tax_types', 'tax_rates'];

    public function up(): void
    {
        foreach (self::PUBLIC_ID_TABLES as $tableName) {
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

        Schema::table('product_prices', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('effective_to');
            $table->string('notes', 500)->nullable()->after('is_active');
        });

        Schema::table('tax_rates', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable()->after('approved_by');
        });
        DB::table('tax_rates')->whereNull('approved_at')->update(['approved_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);

        Schema::table('tax_categories', function (Blueprint $table) {
            $table->boolean('requires_tax_rate')->default(false)->after('description');
        });

        Schema::create('discount_limits', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('code', 30)->unique();
            $table->string('name', 150);
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('max_discount_percent', 9, 4)->nullable();
            $table->decimal('max_discount_amount', 18, 2)->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 500)->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->index(['is_active', 'effective_from']);
        });
        DatabaseGuards::addCheck('discount_limits', 'chk_discount_limits_has_limit', 'max_discount_percent IS NOT NULL OR max_discount_amount IS NOT NULL');
        DatabaseGuards::addCheck('discount_limits', 'chk_discount_limits_percent', 'max_discount_percent IS NULL OR (max_discount_percent >= 0 AND max_discount_percent <= 100)');
        DatabaseGuards::addCheck('discount_limits', 'chk_discount_limits_amount', 'max_discount_amount IS NULL OR max_discount_amount >= 0');
        DatabaseGuards::addCheck('discount_limits', 'chk_discount_limits_dates', 'effective_to IS NULL OR effective_to >= effective_from');
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_limits');

        Schema::table('tax_categories', fn (Blueprint $table) => $table->dropColumn('requires_tax_rate'));
        Schema::table('tax_rates', fn (Blueprint $table) => $table->dropColumn('approved_at'));
        Schema::table('product_prices', fn (Blueprint $table) => $table->dropColumn(['is_active', 'notes']));

        foreach (array_reverse(self::PUBLIC_ID_TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropUnique("{$tableName}_ulid_unique");
                $table->dropColumn('ulid');
            });
        }
    }
};

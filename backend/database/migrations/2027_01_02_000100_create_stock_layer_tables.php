<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIFO stock layers (ADR-0014). A layer is a quantity received together, at one cost, with its
 * batch sale prices. stock_layer_entries records what each movement put in or took out.
 *
 * Stock already on hand becomes one opening layer per product, warehouse and batch, dated the day
 * of this migration, carrying the current quantity and value and the current list prices.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Checked before any table is created: DDL cannot be rolled back.
        $negative = DB::table('inventory_balances')->select('product_id', 'warehouse_id')
            ->groupBy('product_id', 'warehouse_id', 'batch_key')->havingRaw('SUM(quantity_on_hand) < 0')->get();
        if ($negative->isNotEmpty()) {
            throw new RuntimeException('FIFO cannot start with negative stock. Correct these (product_id/warehouse_id) with a stock adjustment first: '
                .$negative->map(fn ($row): string => "{$row->product_id}/{$row->warehouse_id}")->implode(', '));
        }

        Schema::create('stock_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->string('batch_reference', 60)->nullable();
            $table->date('layer_date');
            $table->unitCost('unit_cost');
            $table->quantity('remaining_quantity');
            $table->decimal('remaining_value', 20, 4)->default(0);
            $table->timestamps();

            $table->index(['product_id', 'warehouse_id', 'layer_date', 'id'], 'idx_stock_layers_fifo');
        });
        DatabaseGuards::addCheck('stock_layers', 'chk_stock_layers_remaining', 'remaining_quantity >= 0');

        Schema::create('stock_layer_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_layer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('price_list_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units_of_measure')->restrictOnDelete();
            $table->unitPrice('price');

            $table->unique(['stock_layer_id', 'price_list_id', 'unit_id'], 'uq_stock_layer_prices');
        });

        Schema::create('stock_layer_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_movement_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_layer_id')->constrained()->restrictOnDelete();
            // Signed: positive put into the layer, negative taken out of it.
            $table->decimal('quantity', 18, 4);
            $table->decimal('value', 20, 4);
            // How much of an issue has since come back as a customer return.
            $table->decimal('returned_quantity', 18, 4)->default(0);
            $table->decimal('returned_value', 20, 4)->default(0);
            $table->timestamp('created_at')->useCurrent();
        });

        $this->openingLayers();
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_layer_entries');
        Schema::dropIfExists('stock_layer_prices');
        Schema::dropIfExists('stock_layers');
    }

    private function openingLayers(): void
    {
        $today = now()->toDateString();
        $now = now();

        foreach (DB::table('inventory_valuations')->where('quantity', '>', 0)->orderBy('id')->get() as $valuation) {
            $batches = DB::table('inventory_balances')
                ->where('product_id', $valuation->product_id)->where('warehouse_id', $valuation->warehouse_id)
                ->select('batch_id', DB::raw('SUM(quantity_on_hand) AS quantity'))
                ->groupBy('batch_id')->havingRaw('SUM(quantity_on_hand) > 0')->orderBy('batch_id')->get();

            $valueLeft = (string) $valuation->total_value;
            foreach ($batches as $index => $batch) {
                // The last batch takes what is left so the layers add up to the valuation exactly.
                $value = $index === $batches->count() - 1
                    ? $valueLeft
                    : bcdiv(bcmul((string) $valuation->total_value, (string) $batch->quantity, 8), (string) $valuation->quantity, 4);
                $valueLeft = bcsub($valueLeft, $value, 4);

                DB::table('stock_layers')->insert([
                    'product_id' => $valuation->product_id, 'warehouse_id' => $valuation->warehouse_id, 'batch_id' => $batch->batch_id,
                    'layer_date' => $today, 'unit_cost' => bcdiv($value, (string) $batch->quantity, 6),
                    'remaining_quantity' => $batch->quantity, 'remaining_value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        DB::insert(<<<'SQL'
            INSERT INTO stock_layer_prices (stock_layer_id, price_list_id, unit_id, price)
            SELECT l.id, p.price_list_id, p.unit_id, MAX(p.price)
            FROM stock_layers l
            JOIN product_prices p ON p.product_id = l.product_id AND p.is_active = 1
                AND p.effective_from <= ? AND (p.effective_to IS NULL OR p.effective_to >= ?)
            JOIN price_lists pl ON pl.id = p.price_list_id AND pl.is_active = 1
            GROUP BY l.id, p.price_list_id, p.unit_id
            HAVING COUNT(*) = 1
        SQL, [$today, $today]);
    }
};

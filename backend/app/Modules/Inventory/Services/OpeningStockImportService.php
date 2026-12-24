<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\SpreadsheetImporter;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockAdjustmentReason;
use App\Modules\Products\Models\PriceList;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Loads opening stock of one store from spreadsheet rows as a single posted "OPENING" stock
 * adjustment (Dr Inventory, Cr Opening balance equity). All rows or none.
 *
 * A row without a quantity is skipped, so a template listing every product can be imported
 * with only the counted ones filled in. A product that already has opening stock in the store
 * is refused, which keeps a second import of the same file from doubling the stock.
 */
class OpeningStockImportService
{
    private const REASON_CODE = 'OPENING';

    public function __construct(
        private readonly StockAdjustmentService $adjustments,
        private readonly UnitConversionService $units,
        private readonly SpreadsheetImporter $importer,
    ) {}

    /**
     * @param  list<array<array-key, mixed>>  $rows
     */
    public function import(Warehouse $warehouse, string $date, array $rows, ?string $notes, bool $mayPrice): StockAdjustment
    {
        return DB::transaction(function () use ($warehouse, $date, $rows, $notes, $mayPrice): StockAdjustment {
            $reason = StockAdjustmentReason::query()->where('code', self::REASON_CODE)->firstOrFail();
            // "price_retail" is the sale price on price list RETAIL.
            $priceColumns = PriceList::query()->where('is_active', true)->where('currency_code', config('erp.base_currency'))->get()
                ->mapWithKeys(fn (PriceList $list): array => [$this->priceColumn($list->code) => (int) $list->id])->all();

            $items = [];
            $seen = [];
            $this->importer->run($rows, function (array $row) use ($warehouse, $reason, $priceColumns, $mayPrice, &$items, &$seen): string {
                if (($row['quantity'] ?? null) !== null) {
                    $item = $this->item($row, $warehouse, $reason, $priceColumns, $mayPrice);
                    $key = $item['product_id'].':'.($item['batch_reference'] ?? '');
                    if (isset($seen[$key])) {
                        throw new BusinessRuleException('DUPLICATE_ROW', 'This product and batch is already on an earlier row.');
                    }
                    $seen[$key] = true;
                    $items[] = $item;
                }

                return 'created';
            });

            if ($items === []) {
                throw new BusinessRuleException('DOCUMENT_EMPTY', 'No row has a quantity.');
            }

            $draft = $this->adjustments->createDraft([
                'branch_id' => (int) $warehouse->branch_id,
                'warehouse_id' => (int) $warehouse->id,
                'stock_adjustment_reason_id' => (int) $reason->id,
                'adjustment_date' => $date,
                'notes' => $notes,
                'items' => $items,
            ]);

            return $this->adjustments->post($draft);
        });
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $priceColumns  column => price list id
     * @return array{product_id: int, unit_id: int, direction: string, quantity: string, unit_cost: string, batch_reference: string|null, sale_prices: list<array{price_list_id: int, unit_id: int, price: string}>}
     */
    private function item(array $row, Warehouse $warehouse, StockAdjustmentReason $reason, array $priceColumns, bool $mayPrice): array
    {
        $valid = $this->importer->validate($row, [
            'product_code' => ['required', 'string', $this->importer->codeRule('products')],
            'unit_code' => ['nullable', $this->importer->codeRule('units_of_measure', 'is_active')],
            'quantity' => ['required', 'decimal:0,4', 'gt:0', 'max:99999999999'],
            'unit_cost' => ['required', 'decimal:0,6', 'gt:0', 'max:999999999999'],
            'batch_reference' => ['nullable', 'string', 'max:60'],
        ] + array_fill_keys(array_keys($priceColumns), ['nullable', 'decimal:0,4', 'gt:0', 'max:999999999999']));

        $product = Product::query()->where('code', $valid['product_code'])->first();
        if ($product === null) {
            throw new BusinessRuleException('PRODUCT_NOT_AVAILABLE', "Product {$valid['product_code']} belongs to another branch.");
        }
        if (! $product->is_stock_tracked) {
            throw new BusinessRuleException('PRODUCT_NOT_STOCK_TRACKED', "Product {$product->code} is not stock tracked.");
        }
        if ($product->is_batch_tracked) {
            throw new BusinessRuleException('BATCH_REQUIRED', "Product {$product->code} is batch tracked and cannot be imported here.");
        }
        if ($product->branch_id !== null && (int) $product->branch_id !== (int) $warehouse->branch_id) {
            throw new BusinessRuleException('BRANCH_MISMATCH', "Product {$product->code} belongs to another branch than the store.");
        }
        $alreadyLoaded = DB::table('stock_adjustment_items as i')
            ->join('stock_adjustments as a', 'a.id', '=', 'i.stock_adjustment_id')
            ->where('a.warehouse_id', $warehouse->id)->where('a.stock_adjustment_reason_id', $reason->id)
            ->where('a.status', 'posted')->where('i.product_id', $product->id)
            ->value('a.adjustment_number');
        if ($alreadyLoaded !== null) {
            throw new BusinessRuleException('OPENING_STOCK_EXISTS', "Product {$product->code} already has opening stock in this store ({$alreadyLoaded}).");
        }

        $unitId = $this->importer->idForCode('units_of_measure', $valid['unit_code'] ?? null) ?? (int) $product->base_unit_id;
        $this->units->factorToBase($product, $unitId);

        $prices = [];
        foreach ($priceColumns as $column => $listId) {
            if (($valid[$column] ?? null) !== null) {
                if (! $mayPrice) {
                    throw new BusinessRuleException('PRICE_CHANGE_NOT_ALLOWED', 'You are not allowed to set sale prices. Leave the price columns empty.');
                }
                $prices[] = ['price_list_id' => $listId, 'unit_id' => $unitId, 'price' => (string) $valid[$column]];
            }
        }

        return [
            'product_id' => (int) $product->id,
            'unit_id' => $unitId,
            'direction' => 'in',
            'quantity' => (string) $valid['quantity'],
            'unit_cost' => (string) $valid['unit_cost'],
            'batch_reference' => $valid['batch_reference'] ?? null,
            'sale_prices' => $prices,
        ];
    }

    private function priceColumn(string $code): string
    {
        return 'price_'.trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($code)), '_');
    }
}

<?php

namespace App\Modules\Products\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\SpreadsheetImporter;
use App\Modules\Products\Enums\ProductType;
use App\Modules\Products\Models\Product;
use Illuminate\Validation\Rule;

/**
 * Imports products from spreadsheet rows. A row whose code exists updates that product (when
 * the caller may update); any other row creates one. Empty cells leave a value unchanged.
 *
 * Alternative units and prices are not imported. ProductService still guards the base unit
 * and tracking flags of products that have stock history.
 */
class ProductImportService
{
    /** Spreadsheet column => [table, product column]. */
    private const REFERENCES = [
        'branch_code' => ['branches', 'branch_id'],
        'category_code' => ['product_categories', 'product_category_id'],
        'base_unit_code' => ['units_of_measure', 'base_unit_id'],
        'sales_unit_code' => ['units_of_measure', 'sales_unit_id'],
        'purchase_unit_code' => ['units_of_measure', 'purchase_unit_id'],
        'tax_category_code' => ['tax_categories', 'tax_category_id'],
    ];

    private const FIELDS = ['name', 'barcode', 'short_name', 'description', 'net_weight_grams', 'shelf_life_days', 'reorder_level', 'reorder_quantity', 'negative_stock_limit', 'standard_cost'];

    private const FLAGS = ['is_stock_tracked', 'is_batch_tracked', 'is_sellable', 'is_purchasable', 'is_manufactured'];

    public function __construct(
        private readonly ProductService $products,
        private readonly SpreadsheetImporter $importer,
    ) {}

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return array{total: int, created: int, updated: int}
     */
    public function import(array $rows, bool $canUpdate): array
    {
        return $this->importer->run($rows, fn (array $row): string => $this->importRow($row, $canUpdate));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importRow(array $row, bool $canUpdate): string
    {
        $code = isset($row['code']) ? (string) $row['code'] : null;
        $existing = $code === null ? null : Product::withTrashed()->where('code', $code)->first();
        if ($existing?->trashed()) {
            throw new BusinessRuleException('RECORD_ARCHIVED', "Product {$code} is archived and cannot be imported.");
        }
        if ($existing !== null && ! $canUpdate) {
            throw new BusinessRuleException('FORBIDDEN', "Product {$code} already exists and you may not update products.");
        }

        if (isset($row['product_type'])) {
            $row['product_type'] = $this->productType((string) $row['product_type']);
        }
        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $row) && $row[$flag] !== null) {
                $row[$flag] = $this->importer->boolean($row[$flag]) ?? $row[$flag];
            }
        }

        $required = $existing === null ? 'required' : 'nullable';
        $valid = $this->importer->validate($row, [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/'],
            'name' => [$required, 'string', 'max:200'],
            'barcode' => ['nullable', 'string', 'max:60', Rule::unique('products', 'barcode')->ignore($existing?->id)],
            'short_name' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:2000'],
            'branch_code' => ['nullable', $this->importer->codeRule('branches', 'is_active')],
            'category_code' => [$required, $this->importer->codeRule('product_categories', 'is_active')],
            'product_type' => [$required, Rule::enum(ProductType::class)],
            'base_unit_code' => [$required, $this->importer->codeRule('units_of_measure', 'is_active')],
            'sales_unit_code' => ['nullable', $this->importer->codeRule('units_of_measure', 'is_active')],
            'purchase_unit_code' => ['nullable', $this->importer->codeRule('units_of_measure', 'is_active')],
            'tax_category_code' => ['nullable', $this->importer->codeRule('tax_categories', 'is_active')],
            'is_stock_tracked' => ['nullable', 'boolean'],
            'is_batch_tracked' => ['nullable', 'boolean'],
            'is_sellable' => ['nullable', 'boolean'],
            'is_purchasable' => ['nullable', 'boolean'],
            'is_manufactured' => ['nullable', 'boolean'],
            'net_weight_grams' => ['nullable', 'decimal:0,4', 'min:0', 'max:9999999999'],
            'shelf_life_days' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'reorder_level' => ['nullable', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'reorder_quantity' => ['nullable', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'negative_stock_limit' => ['nullable', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'standard_cost' => ['nullable', 'decimal:0,6', 'min:0', 'max:999999999999'],
        ]);

        $data = [];
        foreach ([...self::FIELDS, ...self::FLAGS, 'product_type'] as $field) {
            if (($valid[$field] ?? null) !== null) {
                $data[$field] = $valid[$field];
            }
        }
        foreach (self::REFERENCES as $column => [$table, $target]) {
            if (($valid[$column] ?? null) !== null) {
                $data[$target] = $this->importer->idForCode($table, $valid[$column]);
            }
        }

        if ($existing !== null) {
            $this->products->update($existing, $data);

            return 'updated';
        }

        $this->products->create(['code' => $valid['code']] + $data);

        return 'created';
    }

    /**
     * Accepts the enum value ("finished_good") or its label ("Finished good").
     */
    private function productType(string $value): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z]+/', '_', trim($value)));
    }
}

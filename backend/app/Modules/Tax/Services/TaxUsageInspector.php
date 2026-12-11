<?php

namespace App\Modules\Tax\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Answers "which documents depend on this tax configuration?" for the tax maintenance services.
 *
 * Sales invoices and purchase invoices store the tax category of each line and the tax rate of
 * each tax component. Drafts count as well as posted documents: a draft keeps the taxes it was
 * priced with and is posted later. Cancelled documents never count.
 */
class TaxUsageInspector
{
    private const OPEN_END = '9999-12-31';

    /** @var array<string, array{document: string, items: string, taxes: string, item_key: string}> */
    private const DOCUMENTS = [
        'sales_invoices' => ['document' => 'sales_invoices', 'items' => 'sales_invoice_items', 'taxes' => 'sales_invoice_item_taxes', 'item_key' => 'sales_invoice_id'],
        'purchase_invoices' => ['document' => 'purchase_invoices', 'items' => 'purchase_invoice_items', 'taxes' => 'purchase_invoice_item_taxes', 'item_key' => 'purchase_invoice_id'],
    ];

    /**
     * Number of non-cancelled documents, per document table, with a line of the tax category
     * dated inside the window.
     *
     * @return array<string, int>
     */
    public function documentsInWindow(int $taxCategoryId, string $from, ?string $to): array
    {
        $counts = [];
        foreach (self::DOCUMENTS as $name => $tables) {
            $count = DB::table("{$tables['items']} as it")
                ->join("{$tables['document']} as d", 'd.id', '=', "it.{$tables['item_key']}")
                ->where('it.tax_category_id', $taxCategoryId)
                ->where('d.status', '<>', 'cancelled')
                ->whereBetween('d.invoice_date', [$from, $to ?? self::OPEN_END])
                ->distinct()
                ->count('d.id');
            if ($count > 0) {
                $counts[$name] = $count;
            }
        }

        return $counts;
    }

    /**
     * Latest date of a non-cancelled document whose taxes used the rate, or null.
     */
    public function lastDocumentDateForRate(int $taxRateId): ?string
    {
        $dates = [];
        foreach (self::DOCUMENTS as $tables) {
            $dates[] = $this->taxLines($tables)->where('t.tax_rate_id', $taxRateId)->max('d.invoice_date');
        }
        $dates[] = DB::table('tax_transactions')->where('tax_rate_id', $taxRateId)->max('transaction_date');

        $dates = array_filter($dates, fn ($date): bool => $date !== null);

        return $dates === [] ? null : CarbonImmutable::parse((string) max($dates))->toDateString();
    }

    public function rateIsUsed(int $taxRateId): bool
    {
        return $this->lastDocumentDateForRate($taxRateId) !== null;
    }

    /**
     * True when any document (or the tax register) used a rate of the tax type.
     */
    public function typeIsUsed(int $taxTypeId): bool
    {
        foreach (self::DOCUMENTS as $tables) {
            if ($this->taxLines($tables)->where('t.tax_type_id', $taxTypeId)->exists()) {
                return true;
            }
        }

        return DB::table('tax_transactions')->where('tax_type_id', $taxTypeId)->exists();
    }

    /**
     * Number of draft sales invoices carrying a tax of the type. Drafts are posted later with
     * the taxes they were priced with, so the type's calculation settings must not move under
     * them.
     */
    public function draftsWithType(int $taxTypeId): int
    {
        return $this->taxLines(self::DOCUMENTS['sales_invoices'])
            ->where('t.tax_type_id', $taxTypeId)
            ->where('d.status', 'draft')
            ->distinct()
            ->count('d.id');
    }

    /**
     * @param  array{document: string, items: string, taxes: string, item_key: string}  $tables
     */
    private function taxLines(array $tables): Builder
    {
        $itemForeignKey = str_replace('_items', '_item_id', $tables['items']);

        return DB::table("{$tables['taxes']} as t")
            ->join("{$tables['items']} as it", 'it.id', '=', "t.{$itemForeignKey}")
            ->join("{$tables['document']} as d", 'd.id', '=', "it.{$tables['item_key']}")
            ->where('d.status', '<>', 'cancelled');
    }
}

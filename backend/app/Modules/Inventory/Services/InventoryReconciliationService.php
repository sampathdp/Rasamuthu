<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Enums\JournalStatus;
use App\Modules\Accounting\Services\AccountResolver;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Proves that the stock projections equal the movement ledger:
 *  - inventory_balances.quantity_on_hand  = SUM(stock_movements.quantity) per bucket
 *  - inventory_valuations.quantity / total_value = SUM(quantity) / SUM(total_cost) per product+warehouse
 *  - stock_layers remaining quantity and value  = inventory_valuations per product+warehouse
 * and compares the total inventory value with the Inventory GL control account.
 *
 * It never "fixes" data automatically: discrepancies are reported for investigation
 * (see docs/inventory/INVENTORY_DESIGN.md, "Reconciliation").
 */
class InventoryReconciliationService
{
    public function __construct(private readonly AccountResolver $accounts) {}

    /**
     * @return array{balanced: bool, ledger_matches_projections: bool, gl_matches_inventory: bool|null, bucket_mismatches: list<array<string, mixed>>, valuation_mismatches: list<array<string, mixed>>, layer_mismatches: list<array<string, mixed>>, inventory_value: string, gl_inventory_balance: string|null, gl_difference: string|null}
     */
    public function reconcile(): array
    {
        $bucketMismatches = DB::select(<<<'SQL'
            SELECT x.product_id, x.warehouse_id, x.location_id, x.batch_key,
                   COALESCE(MAX(x.ledger_qty), 0) AS ledger_quantity, COALESCE(MAX(x.balance_qty), 0) AS balance_quantity
            FROM (
                SELECT product_id, warehouse_id, location_id, IFNULL(batch_id, 0) AS batch_key, SUM(quantity) AS ledger_qty, NULL AS balance_qty
                FROM stock_movements GROUP BY product_id, warehouse_id, location_id, IFNULL(batch_id, 0)
                UNION ALL
                SELECT product_id, warehouse_id, location_id, batch_key, NULL, quantity_on_hand FROM inventory_balances
            ) x
            GROUP BY x.product_id, x.warehouse_id, x.location_id, x.batch_key
            HAVING COALESCE(MAX(x.ledger_qty), 0) <> COALESCE(MAX(x.balance_qty), 0)
        SQL);

        $valuationMismatches = DB::select(<<<'SQL'
            SELECT x.product_id, x.warehouse_id,
                   COALESCE(MAX(x.ledger_qty), 0) AS ledger_quantity, COALESCE(MAX(x.valuation_qty), 0) AS valuation_quantity,
                   COALESCE(MAX(x.ledger_value), 0) AS ledger_value, COALESCE(MAX(x.valuation_value), 0) AS valuation_value
            FROM (
                SELECT product_id, warehouse_id, SUM(quantity) AS ledger_qty, SUM(total_cost) AS ledger_value, NULL AS valuation_qty, NULL AS valuation_value
                FROM stock_movements GROUP BY product_id, warehouse_id
                UNION ALL
                SELECT product_id, warehouse_id, NULL, NULL, quantity, total_value FROM inventory_valuations
            ) x
            GROUP BY x.product_id, x.warehouse_id
            HAVING COALESCE(MAX(x.ledger_qty), 0) <> COALESCE(MAX(x.valuation_qty), 0)
                OR COALESCE(MAX(x.ledger_value), 0) <> COALESCE(MAX(x.valuation_value), 0)
        SQL);

        $layerMismatches = DB::select(<<<'SQL'
            SELECT x.product_id, x.warehouse_id,
                   COALESCE(MAX(x.layer_qty), 0) AS layer_quantity, COALESCE(MAX(x.valuation_qty), 0) AS valuation_quantity,
                   COALESCE(MAX(x.layer_value), 0) AS layer_value, COALESCE(MAX(x.valuation_value), 0) AS valuation_value
            FROM (
                SELECT product_id, warehouse_id, SUM(remaining_quantity) AS layer_qty, SUM(remaining_value) AS layer_value, NULL AS valuation_qty, NULL AS valuation_value
                FROM stock_layers GROUP BY product_id, warehouse_id
                UNION ALL
                SELECT product_id, warehouse_id, NULL, NULL, quantity, total_value FROM inventory_valuations
            ) x
            GROUP BY x.product_id, x.warehouse_id
            HAVING COALESCE(MAX(x.layer_qty), 0) <> COALESCE(MAX(x.valuation_qty), 0)
                OR COALESCE(MAX(x.layer_value), 0) <> COALESCE(MAX(x.valuation_value), 0)
        SQL);

        $inventoryValue = Decimal::money(DB::table('inventory_valuations')->sum('total_value'));

        $glBalance = null;
        $glDifference = null;
        try {
            $inventoryAccountIds = DB::table('warehouses')->whereNotNull('inventory_account_id')->pluck('inventory_account_id')
                ->merge(DB::table('product_categories')->whereNotNull('inventory_account_id')->pluck('inventory_account_id'))
                ->push($this->accounts->idFor(AccountMappingKey::Inventory))
                ->unique()->all();

            $net = DB::table('journal_entry_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->whereIn('e.status', JournalStatus::ledgerStatuses())
                ->whereIn('l.account_id', $inventoryAccountIds)
                ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS net')
                ->value('net');
            $glBalance = (string) Decimal::money($net);
            $glDifference = (string) Decimal::money($inventoryValue->minus($glBalance));
        } catch (BusinessRuleException) {
            // Account mappings not configured yet: ledger-vs-projection checks still apply.
        }

        $toArray = fn (array $rows): array => array_map(fn ($row): array => (array) $row, $rows);

        return [
            'balanced' => $bucketMismatches === [] && $valuationMismatches === [] && $layerMismatches === [] && ($glDifference === null || Decimal::equals($glDifference, '0')),
            'ledger_matches_projections' => $bucketMismatches === [] && $valuationMismatches === [] && $layerMismatches === [],
            'gl_matches_inventory' => $glDifference === null ? null : Decimal::equals($glDifference, '0'),
            'bucket_mismatches' => $toArray($bucketMismatches),
            'valuation_mismatches' => $toArray($valuationMismatches),
            'layer_mismatches' => $toArray($layerMismatches),
            'inventory_value' => (string) $inventoryValue,
            'gl_inventory_balance' => $glBalance,
            'gl_difference' => $glDifference,
        ];
    }
}

<?php

namespace Database\Seeders;

use App\Modules\Accounting\Enums\AccountMappingKey;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Production-safe, idempotent reference data: currency, units of measure, a starting chart of
 * accounts for a Sri Lankan manufacturer/distributor, posting account mappings, tax
 * categories/types (WITHOUT rates), payment methods/terms, adjustment reasons and expense
 * categories. Everything remains editable; re-running never overwrites client changes.
 *
 * Tax rates are intentionally not seeded: they must be entered and approved by the client's
 * accountant with effective dates (docs/tax/TAX_DESIGN.md).
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->currencies();
            $this->unitsOfMeasure();
            $this->chartOfAccounts();
            $this->accountMappings();
            $this->tax();
            $this->paymentReferenceData();
            $this->adjustmentReasons();
            $this->expenseCategories();
        });
    }

    private function currencies(): void
    {
        $this->insertMissing('currencies', 'code', [
            ['code' => 'LKR', 'name' => 'Sri Lankan Rupee', 'symbol' => 'Rs.', 'decimal_places' => 2],
        ]);
    }

    private function unitsOfMeasure(): void
    {
        $this->insertMissing('units_of_measure', 'code', [
            ['code' => 'KG', 'name' => 'Kilogram', 'uom_category' => 'mass', 'ratio_to_category_base' => 1, 'is_category_base' => true, 'decimal_places' => 3],
            ['code' => 'G', 'name' => 'Gram', 'uom_category' => 'mass', 'ratio_to_category_base' => 0.001, 'is_category_base' => false, 'decimal_places' => 2],
            ['code' => 'L', 'name' => 'Litre', 'uom_category' => 'volume', 'ratio_to_category_base' => 1, 'is_category_base' => true, 'decimal_places' => 3],
            ['code' => 'ML', 'name' => 'Millilitre', 'uom_category' => 'volume', 'ratio_to_category_base' => 0.001, 'is_category_base' => false, 'decimal_places' => 0],
            ['code' => 'PCS', 'name' => 'Pieces', 'uom_category' => 'count', 'ratio_to_category_base' => 1, 'is_category_base' => true, 'decimal_places' => 0],
            ['code' => 'PKT', 'name' => 'Packet', 'uom_category' => 'count', 'ratio_to_category_base' => 1, 'is_category_base' => false, 'decimal_places' => 0],
            ['code' => 'BOX', 'name' => 'Box', 'uom_category' => 'package', 'ratio_to_category_base' => 1, 'is_category_base' => true, 'decimal_places' => 0],
            ['code' => 'CARD', 'name' => 'Display card', 'uom_category' => 'package', 'ratio_to_category_base' => 1, 'is_category_base' => false, 'decimal_places' => 0],
            ['code' => 'ROLL', 'name' => 'Roll', 'uom_category' => 'package', 'ratio_to_category_base' => 1, 'is_category_base' => false, 'decimal_places' => 0],
        ]);
    }

    private function chartOfAccounts(): void
    {
        $this->insertMissing('account_categories', 'account_type', [
            ['code' => 'ASSETS', 'name' => 'Assets', 'account_type' => 'asset', 'normal_balance' => 'debit', 'financial_statement' => 'balance_sheet', 'sort_order' => 1],
            ['code' => 'LIABILITIES', 'name' => 'Liabilities', 'account_type' => 'liability', 'normal_balance' => 'credit', 'financial_statement' => 'balance_sheet', 'sort_order' => 2],
            ['code' => 'EQUITY', 'name' => 'Equity', 'account_type' => 'equity', 'normal_balance' => 'credit', 'financial_statement' => 'balance_sheet', 'sort_order' => 3],
            ['code' => 'INCOME', 'name' => 'Income', 'account_type' => 'income', 'normal_balance' => 'credit', 'financial_statement' => 'profit_and_loss', 'sort_order' => 4],
            ['code' => 'COST_OF_SALES', 'name' => 'Cost of Goods Sold', 'account_type' => 'cost_of_sales', 'normal_balance' => 'debit', 'financial_statement' => 'profit_and_loss', 'sort_order' => 5],
            ['code' => 'EXPENSES', 'name' => 'Expenses', 'account_type' => 'expense', 'normal_balance' => 'debit', 'financial_statement' => 'profit_and_loss', 'sort_order' => 6],
        ]);
        $categories = DB::table('account_categories')->pluck('id', 'account_type');

        $groups = [
            ['1000', 'Current Assets', 'asset'], ['1500', 'Non-Current Assets', 'asset'],
            ['2000', 'Current Liabilities', 'liability'], ['2500', 'Non-Current Liabilities', 'liability'],
            ['3000', 'Equity', 'equity'],
            ['4000', 'Revenue', 'income'], ['4500', 'Other Income', 'income'],
            ['5000', 'Cost of Sales', 'cost_of_sales'],
            ['6000', 'Selling & Distribution Expenses', 'expense'], ['6500', 'Administrative Expenses', 'expense'], ['6800', 'Finance Costs', 'expense'],
        ];
        $this->insertMissing('account_groups', 'code', array_map(fn (array $g): array => [
            'code' => $g[0], 'name' => $g[1], 'account_category_id' => $categories[$g[2]], 'sort_order' => (int) $g[0],
        ], $groups));
        $groupIds = DB::table('account_groups')->pluck('id', 'code');
        $groupCategory = DB::table('account_groups')->pluck('account_category_id', 'code');

        // [code, name, group, control/system-only]
        $accounts = [
            ['1010', 'Cash in Hand', '1000', false], ['1020', 'Petty Cash', '1000', false],
            ['1030', 'Sales Representative Cash', '1000', false], ['1100', 'Bank - Main Current Account', '1000', false],
            ['1150', 'Cheques in Hand (Undeposited)', '1000', false], ['1200', 'Trade Receivables', '1000', true],
            ['1210', 'Other Receivables', '1000', false], ['1250', 'Prepayments and Deposits', '1000', false],
            ['1300', 'Inventory - Finished Goods', '1000', true], ['1310', 'Inventory - Raw Materials', '1000', true],
            ['1320', 'Inventory - Packaging Materials', '1000', true], ['1330', 'Work in Progress', '1000', true],
            ['1400', 'VAT Input Recoverable', '1000', true], ['1410', 'Advances to Suppliers', '1000', false],
            ['1510', 'Plant and Machinery', '1500', false], ['1520', 'Motor Vehicles', '1500', false],
            ['1530', 'Furniture and Office Equipment', '1500', false], ['1590', 'Accumulated Depreciation', '1500', false],
            ['2010', 'Trade Payables', '2000', true], ['2020', 'Goods Received Not Invoiced', '2000', true],
            ['2030', 'Accrued Expenses', '2000', false], ['2040', 'Customer Advances', '2000', false],
            ['2100', 'VAT Output Payable', '2000', true], ['2110', 'SSCL Payable', '2000', true],
            ['2120', 'Salaries Payable', '2000', true], ['2130', 'EPF Payable', '2000', true], ['2140', 'ETF Payable', '2000', true],
            ['2510', 'Long-term Borrowings', '2500', false],
            ['3010', 'Capital', '3000', false], ['3020', 'Retained Earnings', '3000', false], ['3030', 'Opening Balance Equity', '3000', false],
            ['4010', 'Sales Revenue', '4000', false], ['4020', 'Sales Returns', '4000', false], ['4030', 'Sales Discounts', '4000', false],
            ['4510', 'Other Income', '4500', false], ['4520', 'Inventory Gains', '4500', false],
            ['5010', 'Cost of Goods Sold', '5000', false], ['5020', 'Production Wastage', '5000', false],
            ['5030', 'Production Variances', '5000', false], ['5040', 'Direct Labour', '5000', false],
            ['6010', 'Vehicle Fuel', '6000', false], ['6020', 'Vehicle Repairs and Maintenance', '6000', false],
            ['6030', 'Sales Commissions', '6000', false], ['6040', 'Delivery and Route Expenses', '6000', false],
            ['6050', 'Free Issues and Samples', '6000', false], ['6060', 'Damaged and Expired Stock', '6000', false],
            ['6510', 'Salaries and Wages', '6500', false], ['6520', 'Rent', '6500', false],
            ['6530', 'Electricity and Water', '6500', false], ['6540', 'Telephone and Internet', '6500', false],
            ['6550', 'Printing and Stationery', '6500', false], ['6560', 'Repairs and Maintenance', '6500', false],
            ['6570', 'Depreciation', '6500', false], ['6580', 'Stock Adjustment Losses', '6500', false],
            ['6590', 'Rounding Differences', '6500', false], ['6600', 'Bank Charges', '6800', false], ['6810', 'Interest Expense', '6800', false],
        ];

        $this->insertMissing('accounts', 'code', array_map(fn (array $a): array => [
            'ulid' => (string) Str::ulid(),
            'code' => $a[0],
            'name' => $a[1],
            'account_group_id' => $groupIds[$a[2]],
            'account_category_id' => $groupCategory[$a[2]],
            'currency_code' => 'LKR',
            'is_control_account' => $a[3],
            'allow_manual_entries' => ! $a[3],
            'is_system' => true,
            'is_active' => true,
        ], $accounts));
    }

    private function accountMappings(): void
    {
        $accounts = DB::table('accounts')->pluck('id', 'code');
        $map = [
            AccountMappingKey::AccountsReceivable->value => '1200', AccountMappingKey::AccountsPayable->value => '2010',
            AccountMappingKey::GoodsReceivedNotInvoiced->value => '2020', AccountMappingKey::Inventory->value => '1300',
            AccountMappingKey::SalesRevenue->value => '4010', AccountMappingKey::SalesDiscounts->value => '4030',
            AccountMappingKey::SalesReturns->value => '4020', AccountMappingKey::CostOfGoodsSold->value => '5010',
            AccountMappingKey::FreeIssueExpense->value => '6050', AccountMappingKey::InventoryAdjustment->value => '6580',
            AccountMappingKey::DamagedStockExpense->value => '6060', AccountMappingKey::CustomerAdvances->value => '2040',
            AccountMappingKey::SupplierAdvances->value => '1410', AccountMappingKey::OpeningBalanceEquity->value => '3030',
            AccountMappingKey::RetainedEarnings->value => '3020', AccountMappingKey::RoundingDifference->value => '6590',
            AccountMappingKey::UndepositedCheques->value => '1150', AccountMappingKey::WorkInProgress->value => '1330',
            AccountMappingKey::ProductionVariance->value => '5030', AccountMappingKey::SalariesExpense->value => '6510',
            AccountMappingKey::SalariesPayable->value => '2120',
        ];

        $this->insertMissing('account_mappings', 'mapping_key', array_map(
            fn (string $key, string $code): array => ['mapping_key' => $key, 'account_id' => $accounts[$code]],
            array_keys($map),
            $map,
        ));
    }

    private function tax(): void
    {
        $accounts = DB::table('accounts')->pluck('id', 'code');

        $this->insertMissing('tax_categories', 'code', [
            ['code' => 'STANDARD', 'name' => 'Standard-rated supplies', 'description' => 'Rates per tax type are maintained in tax_rates with effective dates.'],
            ['code' => 'ZERO_RATED', 'name' => 'Zero-rated supplies', 'description' => 'Confirm applicability with the company accountant.'],
            ['code' => 'EXEMPT', 'name' => 'Exempt supplies', 'description' => 'No tax rate rows are created for exempt supplies.'],
        ]);

        $this->insertMissing('tax_types', 'code', [
            ['code' => 'VAT', 'name' => 'Value Added Tax', 'applies_to' => 'both', 'is_recoverable' => true, 'calculation_order' => 2, 'is_compound' => false,
                'output_account_id' => $accounts['2100'], 'input_account_id' => $accounts['1400'],
                'notes' => 'Rate, registration and whether VAT is levied on an SSCL-inclusive value must be confirmed by the accountant.'],
            ['code' => 'SSCL', 'name' => 'Social Security Contribution Levy', 'applies_to' => 'sales', 'is_recoverable' => false, 'calculation_order' => 1, 'is_compound' => false,
                'output_account_id' => $accounts['2110'], 'input_account_id' => null,
                'notes' => 'Configure only if the company is liable. Rate and liable turnover basis must be confirmed by the accountant.'],
        ]);
    }

    private function paymentReferenceData(): void
    {
        $this->insertMissing('payment_methods', 'code', [
            ['code' => 'CASH', 'name' => 'Cash', 'method_type' => 'cash', 'requires_reference' => false],
            ['code' => 'CHEQUE', 'name' => 'Cheque', 'method_type' => 'cheque', 'requires_reference' => true],
            ['code' => 'BANK_TRANSFER', 'name' => 'Bank transfer / deposit', 'method_type' => 'bank_transfer', 'requires_reference' => true],
            ['code' => 'CARD', 'name' => 'Card', 'method_type' => 'card', 'requires_reference' => true],
        ]);

        $this->insertMissing('payment_terms', 'code', [
            ['code' => 'CASH', 'name' => 'Cash on delivery', 'due_days' => 0, 'is_credit' => false],
            ['code' => 'CR7', 'name' => 'Credit 7 days', 'due_days' => 7, 'is_credit' => true],
            ['code' => 'CR14', 'name' => 'Credit 14 days', 'due_days' => 14, 'is_credit' => true],
            ['code' => 'CR30', 'name' => 'Credit 30 days', 'due_days' => 30, 'is_credit' => true],
        ]);
    }

    private function adjustmentReasons(): void
    {
        $accounts = DB::table('accounts')->pluck('id', 'code');
        $this->insertMissing('stock_adjustment_reasons', 'code', [
            ['code' => 'OPENING', 'name' => 'Opening stock', 'direction' => 'increase', 'account_id' => $accounts['3030']],
            ['code' => 'FOUND', 'name' => 'Stock found / surplus', 'direction' => 'increase', 'account_id' => $accounts['4520']],
            ['code' => 'DAMAGE', 'name' => 'Damaged stock', 'direction' => 'decrease', 'account_id' => $accounts['6060']],
            ['code' => 'EXPIRY', 'name' => 'Expired stock', 'direction' => 'decrease', 'account_id' => $accounts['6060']],
            ['code' => 'SAMPLE', 'name' => 'Samples issued', 'direction' => 'decrease', 'account_id' => $accounts['6050']],
            ['code' => 'WRITE_OFF', 'name' => 'Write-off / shortage', 'direction' => 'decrease', 'account_id' => $accounts['6580']],
            ['code' => 'CORRECTION', 'name' => 'Correction', 'direction' => 'both', 'account_id' => $accounts['6580']],
        ]);
    }

    private function expenseCategories(): void
    {
        $accounts = DB::table('accounts')->pluck('id', 'code');
        $this->insertMissing('expense_categories', 'code', [
            ['code' => 'FUEL', 'name' => 'Vehicle fuel', 'account_id' => $accounts['6010'], 'requires_approval' => true, 'is_available_on_mobile' => true],
            ['code' => 'VEHICLE_REPAIR', 'name' => 'Vehicle repairs', 'account_id' => $accounts['6020'], 'requires_approval' => true, 'is_available_on_mobile' => true],
            ['code' => 'ROUTE', 'name' => 'Route expenses (meals, parking, tolls)', 'account_id' => $accounts['6040'], 'requires_approval' => true, 'is_available_on_mobile' => true],
            ['code' => 'STATIONERY', 'name' => 'Printing and stationery', 'account_id' => $accounts['6550'], 'requires_approval' => true, 'is_available_on_mobile' => false],
            ['code' => 'UTILITIES', 'name' => 'Electricity and water', 'account_id' => $accounts['6530'], 'requires_approval' => true, 'is_available_on_mobile' => false],
            ['code' => 'TELEPHONE', 'name' => 'Telephone and internet', 'account_id' => $accounts['6540'], 'requires_approval' => true, 'is_available_on_mobile' => false],
            ['code' => 'RENT', 'name' => 'Rent', 'account_id' => $accounts['6520'], 'requires_approval' => true, 'is_available_on_mobile' => false],
            ['code' => 'REPAIRS', 'name' => 'Repairs and maintenance', 'account_id' => $accounts['6560'], 'requires_approval' => true, 'is_available_on_mobile' => false],
            ['code' => 'BANK_CHARGES', 'name' => 'Bank charges', 'account_id' => $accounts['6600'], 'requires_approval' => false, 'is_available_on_mobile' => false],
        ]);
    }

    /**
     * Inserts rows whose key value does not exist yet; existing rows are left untouched.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertMissing(string $table, string $key, array $rows): void
    {
        $existing = DB::table($table)->pluck($key)->map(fn ($value) => (string) $value)->all();
        $now = now();

        $new = array_values(array_filter($rows, fn (array $row): bool => ! in_array((string) $row[$key], $existing, true)));
        if ($new === []) {
            return;
        }

        $hasPublicId = Schema::hasColumn($table, 'ulid');
        DB::table($table)->insert(array_map(
            fn (array $row): array => $row + ($hasPublicId ? ['ulid' => (string) Str::ulid()] : []) + ['created_at' => $now, 'updated_at' => $now],
            $new,
        ));
    }
}

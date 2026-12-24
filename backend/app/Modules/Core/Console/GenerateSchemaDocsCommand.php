<?php

namespace App\Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Regenerates docs/database/TABLE_CATALOG.md and DATA_DICTIONARY.md from the migrated
 * schema, so the documentation always describes the database that actually exists.
 * Read-only: it only queries information_schema.
 */
class GenerateSchemaDocsCommand extends Command
{
    protected $signature = 'erp:schema-docs {--path=../docs/database : Output directory, relative to the backend folder}';

    protected $description = 'Generate the table catalog and data dictionary from the migrated database schema';

    /**
     * Module and purpose of each table. Tables missing here are flagged in the output.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const TABLES = [
        'currencies' => ['Organisation', 'ISO currencies; LKR is the base currency.'],
        'companies' => ['Organisation', 'The legal entity operating the ERP (single company, ADR-0003).'],
        'branches' => ['Organisation', 'Branches / business locations of the company.'],
        'departments' => ['Organisation', 'Departments (used by HR and expense analysis).'],
        'financial_years' => ['Accounting', 'Financial years with open/closed status.'],
        'accounting_periods' => ['Accounting', 'Monthly posting periods; closed periods reject postings.'],
        'settings' => ['Organisation', 'Typed key/value system settings.'],
        'users' => ['Identity', 'User accounts with status, lockout and default branch.'],
        'password_reset_tokens' => ['Identity', 'Laravel password reset tokens (self-service reset is planned).'],
        'sessions' => ['Identity', 'Laravel session store (web sessions; the API uses bearer tokens).'],
        'login_histories' => ['Identity', 'Every sign-in attempt with outcome, IP and device.'],
        'roles' => ['Access control', 'Roles (permission bundles).'],
        'permissions' => ['Access control', 'Permission codes synchronised from PermissionRegistry.'],
        'permission_role' => ['Access control', 'Role to permission assignment.'],
        'role_user' => ['Access control', 'User to role assignment with assigning user.'],
        'personal_access_tokens' => ['Identity', 'Sanctum bearer tokens with expiry and optional mobile device.'],
        'audit_logs' => ['Audit', 'Append-only audit trail of business and security events.'],
        'attachments' => ['Platform', 'Polymorphic file attachments (bills, receipts, photos).'],
        'document_sequences' => ['Platform', 'Concurrency-safe document number counters per type/year(/branch).'],
        'idempotency_keys' => ['Platform', 'Stored responses for Idempotency-Key retries.'],
        'account_categories' => ['Accounting', 'Top-level account types (asset, liability, equity, income, cost of sales, expense).'],
        'account_groups' => ['Accounting', 'Hierarchical account groups within categories.'],
        'accounts' => ['Accounting', 'Chart of accounts (ledger accounts).'],
        'account_mappings' => ['Accounting', 'Configurable posting accounts per business purpose (AR, revenue, COGS ...).'],
        'journal_entries' => ['Accounting', 'Journal headers; posted entries are immutable (triggers).'],
        'journal_entry_lines' => ['Accounting', 'Journal debit/credit lines with analysis dimensions.'],
        'account_opening_balances' => ['Accounting', 'Opening balances staged for migration into an opening journal.'],
        'tax_categories' => ['Tax', 'Tax categories assigned to products/customers (standard, zero-rated, exempt).'],
        'tax_types' => ['Tax', 'Tax types (VAT, SSCL ...) with GL accounts and calculation order.'],
        'tax_rates' => ['Tax', 'Effective-dated rates per tax type and category (entered by the client).'],
        'tax_registrations' => ['Tax', 'Company tax registrations and their validity.'],
        'units_of_measure' => ['Products', 'Units of measure (KG, G, PKT, BOX ...).'],
        'product_categories' => ['Products', 'Product categories with optional GL account overrides.'],
        'products' => ['Products', 'Raw materials, packaging, finished and trading goods.'],
        'product_units' => ['Products', 'Alternative units per product with conversion factor to the base unit.'],
        'price_lists' => ['Products', 'Price lists (retail, wholesale ...).'],
        'product_prices' => ['Products', 'Effective-dated selling prices with minimum price.'],
        'discount_limits' => ['Pricing', 'Effective-dated maximum line discount (percent and/or amount), optionally scoped to a product, customer or customer category.'],
        'sales_routes' => ['Distribution', 'Sales routes / territories.'],
        'sales_representatives' => ['Distribution', 'Sales representatives linked to users (employees in Phase 3).'],
        'payment_terms' => ['Parties', 'Payment terms (cash, credit days).'],
        'customer_categories' => ['Parties', 'Customer categories with default price list.'],
        'customers' => ['Parties', 'Customers (shops, wholesalers) with credit control and location.'],
        'customer_contacts' => ['Parties', 'Customer contact persons.'],
        'customer_addresses' => ['Parties', 'Customer billing/delivery addresses.'],
        'suppliers' => ['Parties', 'Suppliers of raw materials, packaging and services.'],
        'supplier_contacts' => ['Parties', 'Supplier contact persons.'],
        'supplier_addresses' => ['Parties', 'Supplier addresses.'],
        'warehouses' => ['Inventory', 'Stores, factory stores and representative stock accounts (a representative owns a warehouse).'],
        'warehouse_locations' => ['Inventory', 'Bins/locations inside a warehouse (default MAIN).'],
        'inventory_batches' => ['Inventory', 'Batches/lots with manufacture and expiry dates.'],
        'inventory_balances' => ['Inventory', 'Projection: quantity per product/warehouse/location/batch.'],
        'inventory_valuations' => ['Inventory', 'Projection: quantity, value and average cost per product/warehouse.'],
        'stock_movements' => ['Inventory', 'Append-only stock ledger; the source of truth for stock.'],
        'stock_adjustment_reasons' => ['Inventory', 'Adjustment reasons with direction and offset GL account.'],
        'stock_adjustments' => ['Inventory', 'Stock adjustment documents.'],
        'stock_adjustment_items' => ['Inventory', 'Stock adjustment lines.'],
        'stock_transfers' => ['Inventory', 'Warehouse/representative transfer documents (load, unload).'],
        'stock_transfer_items' => ['Inventory', 'Stock transfer lines.'],
        'stock_counts' => ['Inventory', 'Physical stock count documents (posting planned).'],
        'stock_count_items' => ['Inventory', 'Counted quantities per product/location.'],
        'banks' => ['Banking', 'Banks.'],
        'cash_bank_accounts' => ['Banking', 'Cash boxes, representative cash and bank accounts, each linked to one GL account.'],
        'payment_methods' => ['Banking', 'Payment methods (cash, cheque, transfer, card).'],
        'cheques' => ['Banking', 'Received and issued cheques with lifecycle status (workflow planned).'],
        'bank_reconciliations' => ['Banking', 'Bank reconciliation headers (workflow planned).'],
        'bank_transactions' => ['Banking', 'Bank-side transactions for reconciliation (workflow planned).'],
        'bank_deposits' => ['Banking', 'Deposits of collected cash/cheques (workflow planned).'],
        'mobile_devices' => ['Mobile sync', 'Registered mobile devices with approval status.'],
        'device_assignments' => ['Mobile sync', 'Device to sales representative assignments over time.'],
        'daily_sales_sessions' => ['Mobile sync', 'Representative day sessions (route, opening/closing).'],
        'sync_batches' => ['Mobile sync', 'Received offline sync batches.'],
        'sync_transactions' => ['Mobile sync', 'One row per offline transaction (unique client ULID) and its outcome.'],
        'sync_errors' => ['Mobile sync', 'Error history per sync attempt.'],
        'gps_locations' => ['GPS', 'GPS points from devices (idempotent per device/client point).'],
        'purchase_orders' => ['Purchasing', 'Purchase orders (service layer planned).'],
        'purchase_order_items' => ['Purchasing', 'Purchase order lines.'],
        'goods_received_notes' => ['Purchasing', 'Goods received notes (service layer planned).'],
        'goods_received_note_items' => ['Purchasing', 'GRN lines.'],
        'production_entries' => ['Production', 'Production entries: finished goods made and received into stock.'],
        'stock_layers' => ['Inventory', 'FIFO layers: stock received together at one cost.'],
        'stock_layer_prices' => ['Inventory', 'Batch sale prices of a stock layer.'],
        'stock_layer_entries' => ['Inventory', 'What each movement put into or took out of a layer.'],
        'production_entry_items' => ['Production', 'Production entry lines.'],
        'production_entry_item_prices' => ['Production', 'Sale price per price list of each production entry line.'],
        'purchase_invoices' => ['Purchasing', 'Supplier invoices (service layer planned).'],
        'purchase_invoice_items' => ['Purchasing', 'Supplier invoice lines.'],
        'purchase_invoice_item_taxes' => ['Purchasing', 'Input tax per supplier invoice line.'],
        'supplier_payments' => ['Purchasing', 'Payments to suppliers (service layer planned).'],
        'supplier_payment_allocations' => ['Purchasing', 'Allocation of supplier payments to invoices.'],
        'purchase_returns' => ['Purchasing', 'Returns to suppliers (service layer planned).'],
        'purchase_return_items' => ['Purchasing', 'Purchase return lines.'],
        'supplier_credit_notes' => ['Purchasing', 'Supplier credit notes (service layer planned).'],
        'supplier_credit_note_allocations' => ['Purchasing', 'Allocation of supplier credit notes.'],
        'supplier_ledger_entries' => ['Purchasing', 'Append-only accounts payable sub-ledger.'],
        'free_issue_schemes' => ['Sales', 'Free-issue rules of products: buy a quantity, get some free.'],
        'sales_invoices' => ['Sales', 'Sales invoices (web and mobile).'],
        'sales_invoice_items' => ['Sales', 'Sales invoice lines with tax category and free-issue flag.'],
        'sales_invoice_item_taxes' => ['Sales', 'Tax components per invoice line, with the rate used.'],
        'sales_returns' => ['Sales', 'Customer returns (service layer planned).'],
        'sales_return_items' => ['Sales', 'Customer return lines with stock condition.'],
        'customer_credit_notes' => ['Sales', 'Customer credit notes (service layer planned).'],
        'customer_credit_note_items' => ['Sales', 'Customer credit note lines.'],
        'customer_credit_note_allocations' => ['Sales', 'Allocation of credit notes to invoices.'],
        'customer_receipts' => ['Collections', 'Customer receipts (web and mobile).'],
        'customer_receipt_payments' => ['Collections', 'Payment lines of a receipt (cash, cheque, transfer).'],
        'customer_receipt_allocations' => ['Collections', 'Allocation of receipts to invoices.'],
        'bank_deposit_items' => ['Banking', 'Receipt payments included in a bank deposit.'],
        'customer_ledger_entries' => ['Collections', 'Append-only accounts receivable sub-ledger.'],
        'expense_categories' => ['Expenses', 'Expense categories with GL account and mobile availability.'],
        'expenses' => ['Expenses', 'Expense claims and bills with approval workflow.'],
        'tax_periods' => ['Tax', 'Tax return periods.'],
        'tax_transactions' => ['Tax', 'Append-only output/input tax register.'],
        'tax_adjustments' => ['Tax', 'Manual tax adjustments (service layer planned).'],
        'tax_payments' => ['Tax', 'Tax payments to the authority (service layer planned).'],
        'cache' => ['Framework', 'Laravel cache (database driver fallback; Redis is used in deployment).'],
        'cache_locks' => ['Framework', 'Laravel cache locks.'],
        'jobs' => ['Framework', 'Laravel database queue (Redis is used in deployment).'],
        'job_batches' => ['Framework', 'Laravel job batches.'],
        'failed_jobs' => ['Framework', 'Failed queued jobs.'],
        'migrations' => ['Framework', 'Applied migrations.'],
    ];

    public function handle(): int
    {
        $directory = base_path((string) $this->option('path'));
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $tables = collect(Schema::getTables())->sortBy('name')->values();
        $foreignKeys = collect(DB::select(<<<'SQL'
            SELECT table_name AS t, column_name AS c, referenced_table_name AS rt, referenced_column_name AS rc
            FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL
        SQL))->groupBy('t');
        $triggers = collect(DB::select('SELECT event_object_table AS t, trigger_name AS name, action_timing AS timing, event_manipulation AS event FROM information_schema.triggers WHERE trigger_schema = DATABASE()'))->groupBy('t');
        $checks = collect(DB::select('SELECT tc.table_name AS t, cc.constraint_name AS name, cc.check_clause AS clause FROM information_schema.table_constraints tc JOIN information_schema.check_constraints cc ON cc.constraint_schema = tc.constraint_schema AND cc.constraint_name = tc.constraint_name WHERE tc.table_schema = DATABASE() AND tc.constraint_type = ?', ['CHECK']))->groupBy('t');

        file_put_contents($directory.'/TABLE_CATALOG.md', $this->catalog($tables, $foreignKeys, $triggers));
        file_put_contents($directory.'/DATA_DICTIONARY.md', $this->dictionary($tables, $foreignKeys, $triggers, $checks));

        $this->info("Documented {$tables->count()} tables in {$directory}.");

        return self::SUCCESS;
    }

    private function catalog($tables, $foreignKeys, $triggers): string
    {
        $out = "# Table Catalog\n\n> Generated by `php artisan erp:schema-docs` from the migrated MySQL schema. Do not edit by hand.\n\n";
        $out .= "Total tables: **{$tables->count()}**. \"Guarded\" marks tables protected by database triggers (append-only or posted-row immutability).\n\n";

        $byModule = $tables->groupBy(fn (array $table): string => self::TABLES[$table['name']][0] ?? 'Unclassified');
        foreach ($byModule->sortKeys() as $module => $moduleTables) {
            $out .= "## {$module}\n\n| Table | Purpose | Columns | FKs | Guarded |\n|---|---|---:|---:|---|\n";
            foreach ($moduleTables as $table) {
                $name = $table['name'];
                $out .= sprintf(
                    "| `%s` | %s | %d | %d | %s |\n",
                    $name,
                    self::TABLES[$name][1] ?? '**Undocumented**',
                    count(Schema::getColumns($name)),
                    count($foreignKeys->get($name, [])),
                    $triggers->has($name) ? 'yes' : '',
                );
            }
            $out .= "\n";
        }

        return $out;
    }

    private function dictionary($tables, $foreignKeys, $triggers, $checks): string
    {
        $out = "# Data Dictionary\n\n> Generated by `php artisan erp:schema-docs` from the migrated MySQL schema. Do not edit by hand.\n\n";
        $out .= "Conventions: BIGINT `id` keys stay internal; `ulid` is the public identifier. Money is DECIMAL(18,2), quantities DECIMAL(18,4), unit costs DECIMAL(18,6), inventory values DECIMAL(20,4), rates DECIMAL(9,4), conversion factors DECIMAL(20,8). Timestamps are UTC; business dates are DATE values in Asia/Colombo.\n\n";

        foreach ($tables as $table) {
            $name = $table['name'];
            $fks = collect($foreignKeys->get($name, []))->keyBy('c');
            $indexes = collect(Schema::getIndexes($name));
            $unique = $indexes->where('unique', true)->flatMap(fn (array $i) => count($i['columns']) === 1 ? $i['columns'] : [])->all();

            $out .= "## `{$name}`\n\n".(self::TABLES[$name][1] ?? '').' Engine: '.($table['engine'] ?? 'n/a').".\n\n";
            $out .= "| Column | Type | Null | Default | Notes |\n|---|---|---|---|---|\n";
            foreach (Schema::getColumns($name) as $column) {
                $notes = [];
                if ($column['name'] === 'id' && $column['auto_increment']) {
                    $notes[] = 'PK';
                }
                if (in_array($column['name'], $unique, true) && $column['name'] !== 'id') {
                    $notes[] = 'unique';
                }
                if ($fks->has($column['name'])) {
                    $notes[] = "FK → `{$fks[$column['name']]->rt}.{$fks[$column['name']]->rc}`";
                }
                if (($column['generation']['type'] ?? null) !== null) {
                    $notes[] = 'generated: '.$column['generation']['expression'];
                }
                $out .= sprintf(
                    "| `%s` | %s | %s | %s | %s |\n",
                    $column['name'],
                    $column['type'],
                    $column['nullable'] ? 'yes' : 'no',
                    $column['default'] === null ? '' : '`'.str_replace('|', '\|', (string) $column['default']).'`',
                    implode('; ', $notes),
                );
            }

            $composite = $indexes->filter(fn (array $i): bool => count($i['columns']) > 1);
            if ($composite->isNotEmpty()) {
                $out .= "\nComposite indexes: ".$composite->map(fn (array $i): string => ($i['unique'] ? 'UNIQUE ' : '').'('.implode(', ', $i['columns']).')')->implode('; ').".\n";
            }
            if ($checks->has($name)) {
                $out .= "\nCheck constraints: ".collect($checks[$name])->map(fn ($c): string => "`{$c->name}`: `".str_replace('`', '', $c->clause).'`')->implode('; ').".\n";
            }
            if ($triggers->has($name)) {
                $out .= "\nTriggers: ".collect($triggers[$name])->map(fn ($t): string => "`{$t->name}` ({$t->timing} {$t->event})")->implode(', ').".\n";
            }
            $out .= "\n";
        }

        return $out;
    }
}

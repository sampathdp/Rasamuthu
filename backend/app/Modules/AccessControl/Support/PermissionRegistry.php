<?php

namespace App\Modules\AccessControl\Support;

/**
 * Single source of truth for permission codes ("module.resource.action").
 * The AccessControlSeeder synchronises this list into the permissions table.
 * Routes reference these codes through the "can:" middleware.
 */
final class PermissionRegistry
{
    /**
     * @return array<string, string> code => description
     */
    public static function all(): array
    {
        return [
            // Administration
            'users.view' => 'View users',
            'users.manage' => 'Create and update users',
            'roles.view' => 'View roles and permissions',
            'roles.manage' => 'Create roles and change role permissions / user roles',
            'audit.view' => 'View audit logs',
            'settings.manage' => 'Manage company, branches and system settings',

            // Master data (Phase 2.1 replaced master_data.view / master_data.manage)
            'master_data.lookups.view' => 'View master-data reference lists (branches, tax categories, payment terms, price lists, customer categories, sales routes)',
            'master_data.products.view' => 'View products, product categories and units of measure',
            'master_data.products.create' => 'Create products',
            'master_data.products.update' => 'Update products and their alternative units',
            'master_data.products.deactivate' => 'Activate, deactivate and archive products',
            'master_data.categories.manage' => 'Create, update and archive product categories',
            'master_data.units.manage' => 'Create, update and delete units of measure',
            'master_data.customers.view' => 'View customers',
            'master_data.customers.view_all' => 'View customers of all sales representatives',
            'master_data.customers.create' => 'Create customers',
            'master_data.customers.update' => 'Update and activate/deactivate customers',
            'master_data.customers.manage_credit' => 'Change customer credit terms (credit allowed, limit, days, payment term)',
            'master_data.customers.manage_opening_balance' => 'Enter and correct customer opening balances',
            'master_data.suppliers.view' => 'View suppliers',
            'master_data.suppliers.create' => 'Create suppliers',
            'master_data.suppliers.update' => 'Update and activate/deactivate suppliers',
            'master_data.warehouses.view' => 'View warehouses',
            'master_data.warehouses.manage' => 'Create, update and activate/deactivate warehouses',
            'master_data.representatives.view' => 'View sales representatives',
            'master_data.representatives.manage' => 'Create and update sales representatives, link users, assign branches',

            // Pricing (Phase 2.2)
            'pricing.view' => 'View price lists, product prices, price history, price lookups, discount limits and commercial configuration',
            'pricing.manage' => 'Create and update price lists and product prices',
            'pricing.discounts.manage' => 'Create and update discount limits',

            // Inventory
            'inventory.view' => 'View stock balances and movements (limited to the user own representative stock without inventory.view_all)',
            'inventory.view_all' => 'View stock of every warehouse and representative, and the stock dashboard',
            'inventory.loading_sheets.confirm' => 'Confirm receipt of a loading sheet for the user own representative stock',
            'inventory.costs.view' => 'View product costs, stock valuation and movement costs (withheld from sales representatives)',
            'inventory.adjust' => 'Create stock adjustments',
            'inventory.adjust.post' => 'Approve and post stock adjustments',
            'inventory.transfer' => 'Create and post stock transfers / representative loading',
            'inventory.count' => 'Perform stock counts',
            'inventory.reconcile' => 'Run inventory ledger reconciliation',

            // Purchasing
            'purchasing.view' => 'View purchasing documents',
            'purchasing.create' => 'Create purchase orders, GRNs and purchase invoices',
            'purchasing.approve' => 'Approve purchase orders',
            'purchasing.post' => 'Post GRNs, purchase invoices and returns',
            'purchasing.payments.create' => 'Create and post supplier payments',

            // Production
            'production.view' => 'View production entries',
            'production.create' => 'Create production entries',
            'production.post' => 'Post production entries to stock and the ledger',

            // Sales
            'sales.invoices.view' => 'View sales invoices',
            'sales.invoices.view_all' => 'View invoices of all sales representatives',
            'sales.invoices.create' => 'Create sales invoices',
            'sales.invoices.post' => 'Approve / post sales invoices',
            'sales.invoices.edit' => 'Edit sales invoices (a posted invoice is reversed and reissued)',
            'sales.invoices.cancel' => 'Cancel draft invoices and reverse posted invoices',
            'sales.credit_limit.override' => 'Post credit sales above the customer credit limit',
            'sales.discounts.override' => 'Apply discounts above the configured discount limits (audited)',
            'sales.prices.override' => 'Enter a selling price other than the configured price on web and mobile invoices (never below the minimum price)',
            'sales.free_issue.create' => 'Mark invoice lines as free issues (zero price; cost charged to the free-issue expense)',
            'sales.returns.create' => 'Create sales returns',
            'sales.returns.post' => 'Post sales returns and credit notes',

            // Collections
            'collections.receipts.view' => 'View customer receipts',
            'collections.receipts.view_all' => 'View receipts of all sales representatives',
            'collections.receipts.create' => 'Create customer receipts',
            'collections.receipts.post' => 'Post and allocate customer receipts',
            'collections.receipts.reverse' => 'Reverse posted customer receipts',

            // Expenses
            'expenses.view' => 'View expenses',
            'expenses.view_all' => 'View expenses of all sales representatives',
            'expenses.create' => 'Create expenses',
            'expenses.approve' => 'Approve or reject expenses',
            'expenses.post' => 'Post approved expenses to the ledger',

            // Accounting
            'accounting.accounts.view' => 'View chart of accounts',
            'accounting.accounts.manage' => 'Create and update accounts',
            'accounting.journals.view' => 'View journal entries',
            'accounting.journals.create' => 'Create manual journal entries',
            'accounting.journals.post' => 'Post journal entries',
            'accounting.journals.reverse' => 'Reverse posted journal entries',
            'accounting.periods.manage' => 'Create financial years, close and reopen periods',
            'accounting.reports.view' => 'View financial reports',
            'accounting.cheques.view' => 'View the cheque register',
            'accounting.cheques.manage' => 'Deposit, clear, return and cancel cheques',
            'accounting.deposits.view' => 'View bank deposits',
            'accounting.deposits.manage' => 'Record and reverse cash bank deposits',
            'accounting.reconciliation.view' => 'View bank reconciliations',
            'accounting.reconciliation.manage' => 'Reconcile bank accounts and record bank charges and interest',

            // Tax
            'tax.view' => 'View tax configuration and tax reports',
            'tax.manage' => 'Maintain tax types, categories and rates',
            'tax.rates.approve' => 'Approve tax rates and end-date approved tax rates',

            // Mobile & GPS
            'mobile.devices.manage' => 'Approve, block and assign mobile devices',
            'mobile.sync' => 'Synchronise transactions from a registered mobile device',
            'gps.view' => 'View GPS monitoring: latest representative locations and route history',

            // Distribution - route management
            'distribution.routes.view' => 'View sales routes, visiting-day schedules and customer route assignments',
            'distribution.routes.manage' => 'Create and update routes, plan representatives by weekday and assign customers to routes',

            // Reports
            'reports.sales.view' => 'View sales reports',
            'reports.receivables.view' => 'View accounts receivable reports',
            'reports.inventory.view' => 'View inventory reports',
        ];
    }

    /**
     * Default role templates. super_administrator bypasses checks and needs no list.
     *
     * @return array<string, array{name: string, permissions: list<string>}>
     */
    public static function defaultRoles(): array
    {
        $all = array_keys(self::all());
        $byPrefix = fn (string ...$prefixes): array => array_values(array_filter(
            $all,
            fn (string $code): bool => array_filter($prefixes, fn (string $p): bool => str_starts_with($code, $p)) !== [],
        ));

        $masterDataViewAll = array_values(array_filter(
            $all,
            fn (string $code): bool => str_starts_with($code, 'master_data.') && (str_ends_with($code, '.view') || str_ends_with($code, '.view_all')),
        ));

        /*
         * Master-data grants are a proposal awaiting business approval
         * (docs/PHASE2_1_COMPLETION_REPORT.md "Proposed role-permission mapping"). Credit terms
         * (master_data.customers.manage_credit) and opening balances
         * (master_data.customers.manage_opening_balance) are held by administrators and, by
         * business decision, sales representatives, who are limited to their own customers.
         *
         * Phase 2.2 (docs/PHASE2_2_COMPLETION_REPORT.md): price and discount-limit maintenance
         * (pricing.manage, pricing.discounts.manage) and discount overrides
         * (sales.discounts.override) are held by administrators only until the business decides.
         * Accountants receive tax.rates.approve through the "tax." prefix; the maker-checker rule
         * still stops anyone approving a rate they entered themselves.
         */
        return [
            'administrator' => [
                'name' => 'Administrator',
                'permissions' => $all,
            ],
            'accountant' => [
                'name' => 'Accountant',
                'permissions' => [...$byPrefix('accounting.', 'tax.', 'expenses.', 'collections.', 'reports.', 'purchasing.', 'production.'),
                    ...$masterDataViewAll, 'inventory.view', 'inventory.costs.view', 'sales.invoices.view', 'sales.invoices.view_all', 'audit.view', 'pricing.view', 'inventory.view_all', 'master_data.customers.manage_opening_balance'],
            ],
            'sales_manager' => [
                'name' => 'Sales Manager',
                'permissions' => [...array_diff($byPrefix('sales.', 'collections.', 'reports.sales', 'reports.receivables'), ['sales.discounts.override', 'sales.invoices.edit']),
                    ...$masterDataViewAll, 'pricing.view', 'master_data.customers.create', 'master_data.customers.update',
                    'inventory.view', 'inventory.view_all', 'inventory.costs.view', 'inventory.transfer', 'gps.view', 'expenses.view', 'expenses.view_all', 'expenses.approve',
                    'distribution.routes.view', 'distribution.routes.manage'],
            ],
            'sales_representative' => [
                'name' => 'Sales Representative',
                'permissions' => ['master_data.lookups.view', 'master_data.products.view', 'master_data.customers.view',
                    'master_data.customers.create', 'master_data.customers.update', 'master_data.customers.manage_credit', 'master_data.customers.manage_opening_balance', 'master_data.warehouses.view', 'pricing.view', 'inventory.view', 'inventory.loading_sheets.confirm', 'sales.invoices.view', 'sales.invoices.create',
                    'sales.returns.create', 'collections.receipts.view', 'collections.receipts.create', 'expenses.create',
                    'expenses.view', 'mobile.sync', 'reports.sales.view'],
            ],
            'storekeeper' => [
                'name' => 'Storekeeper',
                'permissions' => ['master_data.lookups.view', 'master_data.products.view', 'master_data.warehouses.view',
                    'inventory.count', 'purchasing.view', 'reports.inventory.view', 'production.view', 'production.create'],
            ],
            'purchasing_officer' => [
                'name' => 'Purchasing Officer',
                'permissions' => [...$byPrefix('purchasing.'), 'master_data.lookups.view', 'master_data.products.view',
                    'master_data.products.create', 'master_data.products.update', 'master_data.suppliers.view',
                    'master_data.suppliers.create', 'master_data.suppliers.update', 'master_data.warehouses.view', 'inventory.view', 'inventory.view_all', 'inventory.costs.view'],
            ],
            'viewer' => [
                'name' => 'Read-only Viewer',
                'permissions' => array_values(array_unique([
                    ...array_filter($all, fn (string $code): bool => str_ends_with($code, '.view')),
                    'master_data.customers.view_all', 'inventory.view_all',
                    'collections.receipts.view_all',
                    'expenses.view_all',
                ])),
            ],
        ];
    }
}

<?php

/*
|--------------------------------------------------------------------------
| Rasamuthu ERP configuration
|--------------------------------------------------------------------------
| Business-level settings that are environment-independent defaults.
| Tax rates are NOT configured here: they live in the tax_rates table with
| effective dates and are maintained by the client's accountant.
*/

return [

    'business_timezone' => env('ERP_BUSINESS_TIMEZONE', 'Asia/Colombo'),

    'base_currency' => env('ERP_BASE_CURRENCY', 'LKR'),

    /*
    | Whether a customer's opening balance can be corrected after it was entered. Switch off
    | once the balances brought from the old system are confirmed.
    */
    'customer_opening_balance_editable' => (bool) env('ERP_CUSTOMER_OPENING_BALANCE_EDITABLE', true),

    /*
    | Document numbering. Format: {PREFIX}-[{BRANCH}-]{YYYY}-{NNNNNN}
    | Sequences reset each calendar year and are allocated under a row lock
    | inside the caller's database transaction (see DocumentNumberService).
    */
    'document_numbers' => [
        'journal_entry' => ['prefix' => 'JE', 'padding' => 6, 'per_branch' => false],
        'sales_invoice' => ['prefix' => 'INV', 'padding' => 6, 'per_branch' => false],
        'customer_opening_balance' => ['prefix' => 'OB', 'padding' => 6, 'per_branch' => false],
        'sales_return' => ['prefix' => 'SRN', 'padding' => 6, 'per_branch' => false],
        'customer_credit_note' => ['prefix' => 'CCN', 'padding' => 6, 'per_branch' => false],
        'customer_receipt' => ['prefix' => 'RCT', 'padding' => 6, 'per_branch' => false],
        'purchase_order' => ['prefix' => 'PO', 'padding' => 6, 'per_branch' => false],
        'production_entry' => ['prefix' => 'PE', 'padding' => 6, 'per_branch' => false],
        'goods_received_note' => ['prefix' => 'GRN', 'padding' => 6, 'per_branch' => false],
        'purchase_invoice' => ['prefix' => 'PINV', 'padding' => 6, 'per_branch' => false],
        'purchase_return' => ['prefix' => 'PRN', 'padding' => 6, 'per_branch' => false],
        'supplier_credit_note' => ['prefix' => 'SCN', 'padding' => 6, 'per_branch' => false],
        'supplier_payment' => ['prefix' => 'PAY', 'padding' => 6, 'per_branch' => false],
        'stock_adjustment' => ['prefix' => 'ADJ', 'padding' => 6, 'per_branch' => false],
        'stock_transfer' => ['prefix' => 'TRF', 'padding' => 6, 'per_branch' => false],
        'loading_sheet' => ['prefix' => 'LS', 'padding' => 6, 'per_branch' => false],
        'representative_return' => ['prefix' => 'VRT', 'padding' => 6, 'per_branch' => false],
        'representative_damage' => ['prefix' => 'VDM', 'padding' => 6, 'per_branch' => false],
        'stock_count' => ['prefix' => 'CNT', 'padding' => 6, 'per_branch' => false],
        'expense' => ['prefix' => 'EXP', 'padding' => 6, 'per_branch' => false],
        'bank_transaction' => ['prefix' => 'BTX', 'padding' => 6, 'per_branch' => false],
        'bank_deposit' => ['prefix' => 'DEP', 'padding' => 6, 'per_branch' => false],
        'tax_adjustment' => ['prefix' => 'TADJ', 'padding' => 6, 'per_branch' => false],
        'tax_payment' => ['prefix' => 'TPAY', 'padding' => 6, 'per_branch' => false],
    ],

    /*
    | Master-data codes assigned when the code is left empty (e.g. CUS-00001). The web app
    | never sends a code for these records, so every code is generated; product codes are
    | the exception and are always entered by the user.
    | One sequence for all time and all branches; numbers already taken by a manually
    | entered code are skipped.
    */
    'master_codes' => [
        'company' => ['prefix' => 'CMP', 'padding' => 2],
        'branch' => ['prefix' => 'BR', 'padding' => 3],
        'product_category' => ['prefix' => 'CAT', 'padding' => 4],
        'customer' => ['prefix' => 'CUS', 'padding' => 5],
        'supplier' => ['prefix' => 'SUP', 'padding' => 5],
        'warehouse' => ['prefix' => 'WH', 'padding' => 3],
        'sales_representative' => ['prefix' => 'REP', 'padding' => 3],
        'sales_route' => ['prefix' => 'RT', 'padding' => 3],
        'representative_float' => ['prefix' => 'FLT', 'padding' => 5],
    ],

    /*
    | Selling-price resolution (PriceResolutionService). The fixed order is: the price list on
    | the document, the customer's price list, the default price list. The two optional steps
    | below are OFF until the business confirms them (docs/PHASE2_2_COMPLETION_REPORT.md):
    | - use_customer_category_price_list: try the customer category's default price list
    |   after the customer's own list;
    | - fall_back_to_default_price_list: when the selected list has no price for the product
    |   and unit, try the default list instead of reporting PRICE_NOT_FOUND.
    */
    'pricing' => [
        'use_customer_category_price_list' => (bool) env('ERP_PRICING_USE_CUSTOMER_CATEGORY_LIST', false),
        'fall_back_to_default_price_list' => (bool) env('ERP_PRICING_FALL_BACK_TO_DEFAULT_LIST', false),
    ],

    /*
    | Tax configuration controls. Rates themselves live in tax_rates (never here).
    | require_independent_approval: the user who approves a tax rate must not be the user who
    | entered it (maker-checker). Turning it off is a business decision.
    */
    'tax' => [
        'require_independent_approval' => (bool) env('ERP_TAX_REQUIRE_INDEPENDENT_APPROVAL', true),
    ],

    'idempotency' => [
        'ttl_hours' => (int) env('ERP_IDEMPOTENCY_TTL_HOURS', 72),
    ],

    'sync' => [
        'max_batch_items' => (int) env('ERP_SYNC_MAX_BATCH_ITEMS', 200),
        'max_gps_points_per_item' => (int) env('ERP_SYNC_MAX_GPS_POINTS', 500),
        // Invoice numbers handed to a phone at a time, and the count under which it may ask for more.
        'invoice_number_block_size' => (int) env('ERP_SYNC_NUMBER_BLOCK_SIZE', 100),
        'invoice_number_low_water' => (int) env('ERP_SYNC_NUMBER_LOW_WATER', 30),
    ],

    'gps' => [
        'retention_days' => (int) env('ERP_GPS_RETENTION_DAYS', 365),

        // Daily tracking window (business timezone, 24 hour HH:MM). Points outside it are not stored.
        'tracking_start' => env('ERP_GPS_TRACKING_START', '07:30'),
        'tracking_end' => env('ERP_GPS_TRACKING_END', '20:30'),

        // Road matching of recorded points. Provider: none | osrm (self-hosted OSRM, ERP_GPS_MATCH_URL).
        'matching' => [
            'provider' => env('ERP_GPS_MATCH_PROVIDER', 'none'),
            'base_url' => env('ERP_GPS_MATCH_URL'),
            'profile' => env('ERP_GPS_MATCH_PROFILE', 'driving'),
            'timeout_seconds' => (int) env('ERP_GPS_MATCH_TIMEOUT', 10),
            'max_points_per_request' => (int) env('ERP_GPS_MATCH_MAX_POINTS', 100),
            'gap_seconds' => (int) env('ERP_GPS_MATCH_GAP_SECONDS', 600),
            'settle_seconds' => (int) env('ERP_GPS_MATCH_SETTLE_SECONDS', 600),
            'min_confidence' => (float) env('ERP_GPS_MATCH_MIN_CONFIDENCE', 0.5),
            'min_coverage' => (float) env('ERP_GPS_MATCH_MIN_COVERAGE', 0.7),
            // Estimated road routes across tracking gaps: ignore hops shorter than this, reject faster than this.
            'link_min_meters' => (float) env('ERP_GPS_LINK_MIN_METERS', 30),
            'link_max_kmh' => (float) env('ERP_GPS_LINK_MAX_KMH', 120),
        ],
    ],

    'security' => [
        'max_failed_logins' => (int) env('ERP_MAX_FAILED_LOGINS', 5),
        'lockout_minutes' => (int) env('ERP_LOCKOUT_MINUTES', 15),
    ],

    'logging' => [
        'api_requests' => (bool) env('LOG_API_REQUESTS', true),
    ],

    /*
    | Optional defaults for `php artisan erp:create-admin` (never a password).
    */
    'bootstrap_admin' => [
        'username' => env('ERP_ADMIN_USERNAME'),
        'email' => env('ERP_ADMIN_EMAIL'),
    ],

    /*
    | Shared secret for public/ops.php, the deploy-time maintenance endpoint used on hosting
    | without SSH (migrations, cache clearing). Empty or shorter than 32 characters disables it.
    */
    'ops_token' => env('OPS_TOKEN', ''),
];

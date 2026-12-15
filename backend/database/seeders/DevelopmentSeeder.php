<?php

namespace Database\Seeders;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo data for local development: a small Sri Lankan food distributor with branches,
 * products, prices, customers on routes, purchases, sales and collections.
 *
 * Everything that has an API is created through the API as the first super administrator,
 * exactly as the web app would, so codes, document numbers, stock, journals and the
 * customer ledger stay consistent. Only reference rows without an API (customer categories,
 * cash/bank accounts) are inserted directly.
 *
 * Run once on a freshly seeded database: php artisan db:seed --class=DevelopmentSeeder
 */
class DevelopmentSeeder extends Seeder
{
    private string $token;

    private int $tokenId;

    /** @var array<string, string> unit code => public id */
    private array $units = [];

    /** @var array<string, int> unit code => id */
    private array $unitIds = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DevelopmentSeeder refuses to run in production.');
        }
        if (DB::table('companies')->exists() || DB::table('products')->exists()) {
            $this->command->warn('Demo data skipped: the database already has a company or products. Run it on a fresh database (php artisan migrate:fresh --seed).');

            return;
        }

        $admin = User::query()->whereHas('roles', fn ($q) => $q->where('code', Role::SUPER_ADMINISTRATOR))->orderBy('id')->first();
        if ($admin === null) {
            throw new RuntimeException('No super administrator exists. Run php artisan erp:create-admin first.');
        }

        RateLimiter::for('api', fn () => Limit::none());
        $newToken = $admin->createToken('development-seeder');
        $this->token = $newToken->plainTextToken;
        $this->tokenId = (int) $newToken->accessToken->getKey();

        mt_srand(2026);

        try {
            // Not wrapped in one transaction: code and number sequences are created on their own
            // connection and would wait on this one. If a step fails, start again from migrate:fresh.
            $this->seed();
        } finally {
            DB::table('personal_access_tokens')->where('id', $this->tokenId)->delete();
        }
    }

    private function seed(): void
    {
        foreach (DB::table('units_of_measure')->get(['id', 'ulid', 'code']) as $unit) {
            $this->units[$unit->code] = $unit->ulid;
            $this->unitIds[$unit->code] = (int) $unit->id;
        }

        $this->info('Company, financial year and branches');
        $this->api('POST', 'master-data/company', [
            'legal_name' => 'Rasamuthu Food (Private) Limited',
            'trading_name' => 'Rasamuthu Food',
            'business_registration_number' => 'PV 00245781',
            'taxpayer_identification_number' => '114587236',
            'address_line1' => 'No. 42, Main Street',
            'city' => 'Wellawaya',
            'district' => 'Monaragala',
            'province' => 'Uva',
            'postal_code' => '91200',
            'phone' => '055 227 4410',
            'email' => 'info@rasamuthu.lk',
            'financial_year_start_month' => 4,
        ]);
        $this->api('POST', 'accounting/financial-years', ['code' => 'FY2026', 'start_date' => '2026-04-01']);

        $branches = [];
        foreach ([
            ['Head Office - Wellawaya', 'No. 42, Main Street', 'Wellawaya', 'Monaragala', '055 227 4410', true],
        ] as [$name, $address, $city, $district, $phone, $headOffice]) {
            $branches[] = $this->api('POST', 'master-data/branches', [
                'name' => $name, 'address_line1' => $address, 'city' => $city, 'district' => $district,
                'phone' => $phone, 'is_head_office' => $headOffice,
            ]);
        }
        [$ho] = $branches;

        $this->info('Price lists and customer categories');
        $retail = $this->api('POST', 'pricing/price-lists', ['code' => 'RETAIL', 'name' => 'Retail', 'prices_include_tax' => false]);
        $this->api('POST', "pricing/price-lists/{$retail['id']}/make-default");
        $wholesale = $this->api('POST', 'pricing/price-lists', ['code' => 'WHOLESALE', 'name' => 'Wholesale', 'prices_include_tax' => false]);

        $wholesaleId = $this->id('price_lists', $wholesale['id']);
        $categoryIds = [];
        foreach ([['RETAIL', 'Retail shops', null], ['WHOLESALE', 'Wholesale dealers', $wholesaleId], ['SUPERMARKET', 'Supermarkets', null], ['HOTEL', 'Hotels and restaurants', $wholesaleId]] as [$code, $name, $list]) {
            DB::table('customer_categories')->insert([
                'ulid' => (string) Str::ulid(), 'code' => $code, 'name' => $name, 'default_price_list_id' => $list,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $categoryIds[$code] = (string) DB::table('customer_categories')->where('code', $code)->value('ulid');
        }

        $this->info('Product categories and products');
        $categories = [];
        foreach (['spices' => 'Spices & Curry Powders', 'rice' => 'Rice', 'flour' => 'Flour & Grains', 'snacks' => 'Snacks', 'tea' => 'Tea & Beverages', 'condiments' => 'Condiments & Sambols'] as $key => $name) {
            $categories[$key] = $this->api('POST', 'master-data/product-categories', ['name' => $name])['id'];
        }

        $exempt = (string) DB::table('tax_categories')->where('code', 'EXEMPT')->value('ulid');
        // code, name, category, retail price, unit cost, net grams
        $catalogue = [
            ['FG-CHL-100', 'Chilli Powder 100g', 'spices', 260, 178, 100],
            ['FG-CHL-250', 'Chilli Powder 250g', 'spices', 610, 425, 250],
            ['FG-CUR-100', 'Roasted Curry Powder 100g', 'spices', 240, 162, 100],
            ['FG-CUR-250', 'Roasted Curry Powder 250g', 'spices', 560, 390, 250],
            ['FG-TUR-50', 'Turmeric Powder 50g', 'spices', 145, 96, 50],
            ['FG-PEP-50', 'Black Pepper Powder 50g', 'spices', 290, 205, 50],
            ['FG-CIN-50', 'Ceylon Cinnamon Sticks 50g', 'spices', 420, 300, 50],
            ['TG-RIC-SMB5', 'Samba Rice 5kg', 'rice', 1450, 1180, 5000],
            ['TG-RIC-RED5', 'Red Raw Rice 5kg', 'rice', 1250, 1010, 5000],
            ['TG-RIC-KRS5', 'Keeri Samba Rice 5kg', 'rice', 1850, 1530, 5000],
            ['FG-FLR-KUR400', 'Kurakkan Flour 400g', 'flour', 320, 220, 400],
            ['FG-FLR-RIC1K', 'Roasted Rice Flour 1kg', 'flour', 390, 280, 1000],
            ['FG-SNK-MIX200', 'Spicy Mixture 200g', 'snacks', 350, 230, 200],
            ['FG-SNK-MUR150', 'Murukku 150g', 'snacks', 280, 185, 150],
            ['TG-TEA-BLK200', 'Ceylon Black Tea 200g', 'tea', 680, 520, 200],
            ['FG-SAM-LUN100', 'Lunu Miris 100g', 'condiments', 220, 140, 100],
            ['FG-SAM-SEE200', 'Seeni Sambol 200g', 'condiments', 450, 300, 200],
        ];

        $products = [];
        foreach ($catalogue as [$code, $name, $category, $price, $cost, $grams]) {
            $tradingGood = str_starts_with($code, 'TG-');
            $product = $this->api('POST', 'master-data/products', [
                'code' => $code,
                'name' => $name,
                'category_id' => $categories[$category],
                'product_type' => $tradingGood ? 'trading_good' : 'finished_good',
                'base_unit_id' => $this->units['PKT'],
                'sales_unit_id' => $this->units['PKT'],
                'purchase_unit_id' => $this->units['PKT'],
                'tax_category_id' => $exempt,
                'is_stock_tracked' => true,
                'is_sellable' => true,
                'is_purchasable' => false,
                'is_manufactured' => ! $tradingGood,
                'net_weight_grams' => (string) $grams,
                'shelf_life_days' => $tradingGood ? 365 : 180,
                'reorder_level' => '50',
                'reorder_quantity' => '200',
                'standard_cost' => (string) $cost,
                'units' => [['unit_id' => $this->units['PKT'], 'factor_to_base' => '1', 'is_sales_unit' => true, 'is_purchase_unit' => true]],
            ]);
            foreach ([[$retail['id'], $price], [$wholesale['id'], round($price * 0.9)]] as [$list, $amount]) {
                $this->api('POST', 'pricing/prices', [
                    'price_list_id' => $list, 'product_id' => $product['id'], 'unit_id' => $this->units['PKT'],
                    'price' => (string) $amount, 'minimum_price' => (string) round($cost * 1.05), 'effective_from' => '2026-04-01',
                ]);
            }
            $products[] = ['id' => $this->id('products', $product['id']), 'price' => $price, 'cost' => $cost];
        }

        $this->info('Raw and packaging materials');
        $materials = [];
        foreach ([
            ['RM-CHL-DRY', 'Dried Chilli', 'raw_material', 'KG', 640],
            ['RM-TUR-ROOT', 'Turmeric Roots', 'raw_material', 'KG', 310],
            ['RM-COR-SEED', 'Coriander Seeds', 'raw_material', 'KG', 420],
            ['PM-POUCH-100', 'Pouch 100g', 'packaging_material', 'PKT', 12],
            ['PM-CARTON-24', 'Carton 24 pack', 'packaging_material', 'PKT', 85],
        ] as [$code, $name, $type, $unit, $cost]) {
            $material = $this->api('POST', 'master-data/products', [
                'code' => $code, 'name' => $name, 'category_id' => $categories['spices'], 'product_type' => $type,
                'base_unit_id' => $this->units[$unit], 'purchase_unit_id' => $this->units[$unit], 'tax_category_id' => $exempt,
                'is_stock_tracked' => true, 'is_sellable' => false, 'is_purchasable' => true, 'is_manufactured' => false,
                'standard_cost' => (string) $cost,
                'units' => [['unit_id' => $this->units[$unit], 'factor_to_base' => '1', 'is_purchase_unit' => true]],
            ]);
            $materials[] = ['id' => $material['id'], 'cost' => $cost, 'type' => $type];
        }

        $this->info('Warehouses and sales representatives');
        $stores = [];
        foreach ([[$ho, 'Wellawaya Main Store']] as [$branch, $name]) {
            $stores[$branch['id']] = $this->api('POST', 'master-data/warehouses', [
                'name' => $name, 'branch_id' => $branch['id'], 'warehouse_type' => 'finished_goods',
                'is_sellable_stock' => true, 'address' => $branch['address_line1'].', '.$branch['city'],
            ]);
        }
        $rawStore = $this->api('POST', 'master-data/warehouses', [
            'name' => 'Wellawaya Raw Material Store', 'branch_id' => $ho['id'], 'warehouse_type' => 'raw_material', 'is_sellable_stock' => false,
        ]);
        $this->api('POST', 'master-data/warehouses', ['name' => 'Wellawaya Returns & Damages', 'branch_id' => $ho['id'], 'warehouse_type' => 'damaged', 'is_sellable_stock' => false]);

        $reps = [];
        foreach ([
            [$ho, 'Nuwan Perera', '198734501234', '077 412 3456'],
            [$ho, 'Chaminda Silva', '199012309876', '071 556 2398'],
            [$ho, 'Ruwan Bandara', '198845602345', '076 334 9081'],
            [$ho, 'Kasun Rathnayake', '199265407654', '070 228 6643'],
        ] as [$branch, $name, $nic, $phone]) {
            $reps[] = $this->api('POST', 'master-data/sales-representatives', [
                'name' => $name, 'branch_id' => $branch['id'], 'nic_number' => $nic, 'phone' => $phone,
                'joined_on' => '2024-02-01', 'cash_holding_limit' => '150000',
            ]);
        }

        $this->info('Routes and schedules');
        $routes = [];
        foreach ([
            [$ho, 'Wellawaya Town', 'Wellawaya', 0],
            [$ho, 'Buttala - Kataragama', 'Buttala', 1],
            [$ho, 'Thanamalwila', 'Thanamalwila', 0],
            [$ho, 'Monaragala Town', 'Monaragala', 2],
            [$ho, 'Badalkumbura', 'Badalkumbura', 2],
            [$ho, 'Okkampitiya', 'Okkampitiya', 3],
        ] as $index => [$branch, $name, $area, $rep]) {
            $route = $this->api('POST', 'distribution/routes', ['name' => $name, 'area' => $area, 'branch_id' => $branch['id']]);
            $routes[] = $route + ['_branch' => $branch, '_rep' => $reps[$rep], '_area' => $area];
            // Each route runs on two weekdays; the day pairs never clash for a representative.
            foreach ([[1, 4], [2, 5], [3, 6], [1, 4], [2, 5], [1, 4]][$index] as $day) {
                $this->api('POST', "distribution/routes/{$route['id']}/schedules", [
                    'day_of_week' => $day, 'sales_representative_id' => $reps[$rep]['id'],
                    'effective_from' => '2026-11-01',
                ]);
            }
        }
        $this->info('Suppliers');
        $cr30 = (string) DB::table('payment_terms')->where('code', 'CR30')->value('ulid');
        $suppliers = [];
        foreach ([
            ['Uva Spice Growers Co-operative', 'Badulla', '055 222 4567', 'Bank of Ceylon'],
            ['Polonnaruwa Rice Mills (Pvt) Ltd', 'Polonnaruwa', '027 222 8890', "People's Bank"],
            ['Lanka Packaging Solutions', 'Kandy', '081 238 7712', 'Commercial Bank'],
            ['Dimbula Tea Traders', 'Nuwara Eliya', '052 223 4410', 'Hatton National Bank'],
            ['Southern Grains & Flour', 'Matara', '041 222 6631', 'Sampath Bank'],
        ] as [$name, $city, $phone, $bank]) {
            $suppliers[] = $this->api('POST', 'master-data/suppliers', [
                'name' => $name, 'business_name' => $name, 'payment_term_id' => $cr30, 'credit_days' => 30,
                'phone' => $phone, 'bank_name' => $bank, 'bank_account_name' => $name, 'bank_account_number' => (string) mt_rand(1000000000, 9999999999),
                'contacts' => [['name' => 'Accounts Officer', 'designation' => 'Accounts', 'phone' => $phone, 'is_primary' => true]],
                'addresses' => [['address_type' => 'billing', 'line1' => 'Main Road', 'city' => $city, 'is_default' => true]],
            ]);
        }

        $this->info('Customers');
        $shopNames = ['Lakmal Stores', 'Sumudu Grocery', 'New Lanka Traders', 'Siri Sevana Stores', 'Ranjith Food City', 'Dilshan Mini Mart',
            'Thilini Stores', 'Gamini Trade Centre', 'Pubudu Grocery', 'Janatha Stores', 'Sisira Super', 'Wasantha Traders',
            'Ama Hotel', 'Green Valley Restaurant', 'Mahinda Wholesale', 'Nimal Distributors', 'Kumara Stores', 'Priyantha Grocery',
            'Saman Mini Mart', 'Lucky Super Centre', 'Rathna Stores', 'Ella Rock Cafe', 'Hill Top Hotel', 'Uva Wholesale Dealers'];
        $customers = [];
        foreach ($shopNames as $i => $name) {
            $route = $routes[$i % count($routes)];
            $category = str_contains($name, 'Hotel') || str_contains($name, 'Restaurant') || str_contains($name, 'Cafe') ? 'HOTEL'
                : (str_contains($name, 'Wholesale') || str_contains($name, 'Distributors') ? 'WHOLESALE'
                    : (str_contains($name, 'Super') || str_contains($name, 'Food City') ? 'SUPERMARKET' : 'RETAIL'));
            $phone = sprintf('07%d %03d %04d', mt_rand(0, 8), mt_rand(100, 999), mt_rand(1000, 9999));
            $customer = $this->api('POST', 'master-data/customers', [
                'name' => $name,
                'business_name' => $name,
                'branch_id' => $route['_branch']['id'],
                'category_id' => $categoryIds[$category],
                'sales_route_id' => $route['id'],
                'sales_representative_id' => $route['_rep']['id'],
                'price_list_id' => in_array($category, ['WHOLESALE', 'HOTEL'], true) ? $wholesale['id'] : null,
                'tax_category_id' => $exempt,
                'phone' => $phone,
                'contacts' => [['name' => 'Owner', 'designation' => 'Owner', 'mobile' => $phone, 'is_primary' => true]],
                'addresses' => [['address_type' => 'billing', 'line1' => sprintf('No. %d, Main Street', mt_rand(1, 250)), 'city' => $route['_area'], 'district' => $route['_branch']['district'], 'province' => 'Uva', 'is_default' => true]],
            ]);
            $credit = $i % 3 !== 2;
            if ($credit) {
                $this->api('PUT', "master-data/customers/{$customer['id']}/credit", [
                    'is_credit_allowed' => true,
                    'credit_limit' => $category === 'WHOLESALE' ? '500000' : '150000',
                    'credit_days' => 30,
                    'payment_term_id' => $cr30,
                ]);
            }
            $customers[] = ['id' => $this->id('customers', $customer['id']), 'credit' => $credit, 'route' => $route];
        }

        $this->info('Cash and bank accounts');
        $cashAccounts = [];
        foreach ([[$ho, '1010']] as $n => [$branch, $glCode]) {
            $cashAccounts[$branch['id']] = (int) DB::table('cash_bank_accounts')->insertGetId([
                'ulid' => (string) Str::ulid(), 'code' => sprintf('CASH-%02d', $n + 1), 'name' => 'Cash in hand - '.$branch['city'],
                'account_kind' => 'cash', 'branch_id' => $this->id('branches', $branch['id']), 'currency_code' => 'LKR',
                'gl_account_id' => $this->accountId($glCode), 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $bankAccount = (int) DB::table('cash_bank_accounts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'BANK-01', 'name' => 'Bank of Ceylon - Current Account', 'account_kind' => 'bank',
            'branch_id' => $this->id('branches', $ho['id']), 'bank_branch' => 'Wellawaya', 'account_number' => '0072451890',
            'currency_code' => 'LKR', 'gl_account_id' => $this->accountId('1100'), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->info('Goods received notes (raw and packaging materials)');
        foreach (['2026-11-02', '2026-11-18', '2026-12-03'] as $round => $date) {
            $grn = $this->api('POST', 'purchasing/grns', [
                'supplier_id' => $suppliers[0]['id'], 'warehouse_id' => $rawStore['id'], 'received_date' => $date,
                'supplier_delivery_reference' => 'DN-'.mt_rand(10000, 99999),
                'items' => array_map(fn (array $m): array => [
                    'product_id' => $m['id'],
                    'quantity' => (string) (mt_rand(8, 20) * ($m['type'] === 'raw_material' ? 10 : 100) * ($round === 0 ? 2 : 1)),
                    'unit_cost' => (string) $m['cost'],
                ], $materials),
            ]);
            $this->api('POST', "purchasing/grns/{$grn['id']}/post");
        }

        $this->info('Production entries (manufactured goods) and opening stock (bought-in trading goods)');
        $producible = array_filter(array_keys($catalogue), fn (int $i): bool => ! str_starts_with($catalogue[$i][0], 'TG-'));
        $bought = array_diff(array_keys($catalogue), $producible);
        $openingReason = (int) DB::table('stock_adjustment_reasons')->where('code', 'OPENING')->value('id');
        foreach ($stores as $store) {
            foreach (['2026-11-03', '2026-11-19', '2026-12-04'] as $round => $date) {
                $entry = $this->api('POST', 'production/entries', [
                    'warehouse_id' => $store['id'],
                    'production_date' => $date,
                    'batch_reference' => sprintf('B%s-%02d', substr($date, 2, 2).substr($date, 5, 2), $round + 1),
                    'items' => array_map(fn (int $index): array => [
                        'product_id' => $this->ulid('products', $products[$index]['id']),
                        'quantity' => (string) (mt_rand(8, 20) * 10 * ($round === 0 ? 2 : 1)),
                        'unit_cost' => (string) $catalogue[$index][4],
                    ], array_values($producible)),
                ]);
                $this->api('POST', "production/entries/{$entry['id']}/post");
            }

            $adjustment = $this->api('POST', 'inventory/adjustments', [
                'branch_id' => $this->id('branches', $ho['id']),
                'warehouse_id' => $this->id('warehouses', $store['id']),
                'stock_adjustment_reason_id' => $openingReason,
                'adjustment_date' => '2026-11-01',
                'notes' => 'Development opening stock for bought-in trading goods',
                'items' => array_map(fn (int $index): array => [
                    'product_id' => $products[$index]['id'],
                    'unit_id' => $this->id('units_of_measure', $this->units['PKT']),
                    'direction' => 'in',
                    'quantity' => (string) (mt_rand(25, 60) * 10),
                    'unit_cost' => (string) $catalogue[$index][4],
                ], array_values($bought)),
            ]);
            $this->api('POST', "inventory/adjustments/{$adjustment['id']}/post");
        }

        $this->info('Sales invoices');
        $start = CarbonImmutable::parse('2026-11-05');
        $today = CarbonImmutable::today();
        $invoices = [];
        for ($i = 0; $i < 60; $i++) {
            $customer = $customers[mt_rand(0, count($customers) - 1)];
            $date = $start->addDays(mt_rand(0, max(0, (int) $start->diffInDays($today) - 1)));
            if ($date->isSunday()) {
                $date = $date->subDay();
            }
            $branch = $customer['route']['_branch'];
            $lines = [];
            $pool = range(0, count($products) - 1);
            shuffle($pool);
            foreach (array_slice($pool, 0, mt_rand(2, 6)) as $p) {
                $lines[] = [
                    'product_id' => $products[$p]['id'],
                    'unit_id' => $this->unitIds['PKT'],
                    'quantity' => (string) mt_rand(2, 24),
                    'discount_percent' => mt_rand(0, 4) === 0 ? '5' : null,
                ];
            }
            $saleType = $customer['credit'] && mt_rand(0, 2) > 0 ? 'credit' : 'cash';
            $invoice = $this->api('POST', 'sales/invoices', [
                'branch_id' => $this->id('branches', $branch['id']),
                'customer_id' => $customer['id'],
                'warehouse_id' => $this->id('warehouses', $stores[$branch['id']]['id']),
                'sale_type' => $saleType,
                'invoice_date' => $date->toDateString(),
                'sales_representative_id' => $this->id('sales_representatives', $customer['route']['_rep']['id']),
                'post' => true,
                'items' => array_map(fn (array $line): array => array_filter($line, fn ($v) => $v !== null), $lines),
            ]);
            if ($saleType === 'credit') {
                $invoices[] = ['customer' => $customer, 'branch' => $branch, 'date' => $date, 'total' => (string) ($invoice['grand_total'] ?? '0')];
            }
        }

        $this->info('Customer receipts');
        $cash = (int) DB::table('payment_methods')->where('code', 'CASH')->value('id');
        $transfer = (int) DB::table('payment_methods')->where('code', 'BANK_TRANSFER')->value('id');
        foreach ($invoices as $n => $invoice) {
            if ($n % 2 === 1 || (float) $invoice['total'] <= 0) {
                continue;
            }
            $full = $n % 4 === 0;
            $amount = $full ? $invoice['total'] : number_format(floor((float) $invoice['total'] / 2), 2, '.', '');
            $byBank = $n % 8 === 0;
            $this->api('POST', 'collections/receipts', [
                'branch_id' => $this->id('branches', $invoice['branch']['id']),
                'customer_id' => $invoice['customer']['id'],
                'receipt_date' => min($invoice['date']->addDays(mt_rand(1, 10)), $today)->toDateString(),
                'sales_representative_id' => $this->id('sales_representatives', $invoice['customer']['route']['_rep']['id']),
                'payments' => [[
                    'payment_method_id' => $byBank ? $transfer : $cash,
                    'cash_bank_account_id' => $byBank ? $bankAccount : $cashAccounts[$invoice['branch']['id']],
                    'amount' => $amount,
                    'reference' => $byBank ? 'TRF-'.mt_rand(100000, 999999) : null,
                ]],
                'auto_allocate' => true,
            ]);
        }

        $this->command->info(sprintf(
            'Demo data ready: %d branches, %d products, %d customers, %d suppliers, %d routes, %d GRNs, %d invoices.',
            count($branches), count($products), count($customers), count($suppliers), count($routes),
            DB::table('goods_received_notes')->count(), DB::table('sales_invoices')->count(),
        ));
    }

    /**
     * Sends one API request as the seeding administrator and returns its "data".
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function api(string $method, string $uri, array $body = []): array
    {
        $request = Request::create('/api/v1/'.$uri, $method, server: [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], content: $method === 'GET' ? null : json_encode($body, JSON_THROW_ON_ERROR));

        $response = app(HttpKernel::class)->handle($request);
        $json = json_decode((string) $response->getContent(), true);

        if ($response->getStatusCode() >= 300) {
            throw new RuntimeException("{$method} {$uri} failed with {$response->getStatusCode()}: ".Str::limit((string) $response->getContent(), 1500));
        }

        return is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    private function id(string $table, string $ulid): int
    {
        return (int) DB::table($table)->where('ulid', $ulid)->value('id');
    }

    private function ulid(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('ulid');
    }

    private function accountId(string $code): int
    {
        return (int) DB::table('accounts')->where('code', $code)->value('id');
    }

    private function info(string $step): void
    {
        $this->command?->line("  <comment>·</comment> {$step}");
    }
}

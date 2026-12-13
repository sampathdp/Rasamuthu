<?php

namespace Tests\Concerns;

use App\Modules\AccessControl\Models\Permission;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Accounting\Services\AccountingPeriodService;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Company;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Data\StockMovementData;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Services\InventoryLedgerService;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Builds a minimal, realistic ERP context on top of the production reference seeders:
 * company, head-office branch, open financial year, default price list.
 */
trait BuildsErpFixtures
{
    protected Company $company;

    protected Branch $branch;

    protected function setUpErp(string $financialYearStart = '2026-04-01'): void
    {
        $this->company = Company::query()->create([
            'ulid' => (string) Str::ulid(),
            'code' => 'WIE',
            'legal_name' => 'Test Manufacturing (Private) Limited',
            'base_currency_code' => 'LKR',
        ]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'HO', 'is_head_office' => true]);

        // Every branch needs a cash account: posting a cash sale records its receipt there (BD-09).
        DB::table('cash_bank_accounts')->insert([
            'ulid' => (string) Str::ulid(), 'code' => 'CB1010', 'name' => 'Cash 1010', 'account_kind' => 'cash',
            'branch_id' => $this->branch->id, 'currency_code' => 'LKR', 'gl_account_id' => $this->accountId('1010'),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(AccountingPeriodService::class)->createFinancialYear('FY'.substr($financialYearStart, 0, 4), $financialYearStart);

        DB::table('price_lists')->insert([
            'ulid' => (string) Str::ulid(), 'code' => 'RETAIL', 'name' => 'Retail', 'currency_code' => 'LKR', 'prices_include_tax' => false,
            'is_default' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function accountId(string $code): int
    {
        return (int) DB::table('accounts')->where('code', $code)->value('id');
    }

    protected function unitId(string $code): int
    {
        return (int) DB::table('units_of_measure')->where('code', $code)->value('id');
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWithPermissions(array $permissions, array $attributes = []): User
    {
        $user = User::factory()->create(['default_branch_id' => $this->branch->id] + $attributes);
        if ($permissions !== []) {
            $role = Role::query()->create(['code' => 'test_'.Str::lower(Str::random(8)), 'name' => 'Test role', 'is_system' => false]);
            $role->permissions()->sync(Permission::query()->whereIn('code', $permissions)->pluck('id'));
            $user->roles()->attach($role->id);
        }
        app(PermissionResolver::class)->flush();

        return $user;
    }

    protected function superAdministrator(): User
    {
        $user = User::factory()->create(['default_branch_id' => $this->branch->id]);
        $user->roles()->attach(Role::query()->where('code', Role::SUPER_ADMINISTRATOR)->value('id'));
        app(PermissionResolver::class)->flush();

        return $user;
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function actingWithPermissions(array $permissions): User
    {
        $user = $this->userWithPermissions($permissions);
        Sanctum::actingAs($user);

        return $user;
    }

    protected function warehouse(array $attributes = []): Warehouse
    {
        return Warehouse::factory()->create(['branch_id' => $this->branch->id] + $attributes);
    }

    protected function product(string $price = '100.0000', array $attributes = []): Product
    {
        $product = Product::factory()->create($attributes);
        DB::table('product_units')->insert([
            'product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'factor_to_base' => 1,
            'is_sales_unit' => true, 'is_purchase_unit' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_prices')->insert([
            'ulid' => (string) Str::ulid(),
            'price_list_id' => DB::table('price_lists')->where('code', 'RETAIL')->value('id'),
            'product_id' => $product->id, 'unit_id' => $product->base_unit_id,
            'price' => $price, 'minimum_price' => '0', 'effective_from' => '2026-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }

    protected function customer(array $attributes = []): Customer
    {
        return Customer::factory()->create(['branch_id' => $this->branch->id] + $attributes);
    }

    /**
     * Receives opening stock through the inventory ledger (no journal; tests that need the
     * GL side post their own opening journal).
     */
    protected function receiveStock(Product $product, Warehouse $warehouse, string $quantity, string $unitCost, string $date = '2026-12-01'): void
    {
        app(InventoryLedgerService::class)->post('test_opening', random_int(1, PHP_INT_MAX >> 8), 'TEST-OPEN', $date, [
            new StockMovementData(
                productId: $product->id,
                warehouseId: $warehouse->id,
                locationId: $warehouse->defaultLocationId(),
                quantity: $quantity,
                movementType: MovementType::OpeningStock,
                enteredUnitId: (int) $product->base_unit_id,
                enteredQuantity: $quantity,
                unitCost: $unitCost,
            ),
        ]);
    }

    /**
     * Creates an APPROVED rate for the STANDARD category. Rates in tests are synthetic
     * fixtures, not statements about Sri Lankan law.
     */
    protected function standardTaxRate(string $taxTypeCode, string $rate, string $effectiveFrom, ?string $effectiveTo = null): int
    {
        return (int) DB::table('tax_rates')->insertGetId([
            'ulid' => (string) Str::ulid(),
            'approved_at' => now(),
            'tax_type_id' => DB::table('tax_types')->where('code', $taxTypeCode)->value('id'),
            'tax_category_id' => DB::table('tax_categories')->where('code', 'STANDARD')->value('id'),
            'rate' => $rate,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function taxCategoryId(string $code): int
    {
        return (int) DB::table('tax_categories')->where('code', $code)->value('id');
    }
}

<?php

namespace Tests\Feature\Pricing;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Support\PermissionRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class PricingPermissionsTest extends TestCase
{
    use BuildsErpFixtures, UsesSeededDatabase;

    private const NEW_CODES = ['pricing.view', 'pricing.manage', 'pricing.discounts.manage', 'sales.discounts.override', 'tax.rates.approve'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_migration_adds_the_codes_to_an_existing_database_and_grants_them_to_administrators_only(): void
    {
        DB::table('permissions')->whereIn('code', self::NEW_CODES)->delete();
        $administrator = Role::query()->where('code', 'administrator')->firstOrFail();
        $accountant = Role::query()->where('code', 'accountant')->firstOrFail();

        $migration = require database_path('migrations/2026_12_12_000200_add_pricing_and_tax_permissions.php');
        $migration->up();

        $this->assertSame(5, DB::table('permissions')->whereIn('code', self::NEW_CODES)->count());
        $this->assertSame([], array_values(array_diff(self::NEW_CODES, $administrator->permissions()->pluck('code')->all())));
        $this->assertSame([], array_values(array_intersect(self::NEW_CODES, $accountant->permissions()->pluck('code')->all())), 'Existing non-admin roles receive nothing implicitly.');
    }

    public function test_default_templates_keep_price_maintenance_and_discount_overrides_with_administrators(): void
    {
        $roles = collect(PermissionRegistry::defaultRoles());
        foreach (['pricing.manage', 'pricing.discounts.manage', 'sales.discounts.override'] as $code) {
            $this->assertSame(['administrator'], $roles->filter(fn (array $role): bool => in_array($code, $role['permissions'], true))->keys()->all(), $code);
        }
        $this->assertContains('tax.rates.approve', $roles['accountant']['permissions']);
        $this->assertContains('pricing.view', $roles['sales_representative']['permissions']);
        $this->assertNotContains('tax.manage', $roles['sales_manager']['permissions']);
    }
}

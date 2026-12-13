<?php

namespace Tests\Feature\MasterData;

use App\Modules\AccessControl\Models\Permission;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Company;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class CompanySetupApiTest extends TestCase
{
    use BuildsMasterDataFixtures, UsesSeededDatabase;

    /**
     * Unlike BuildsErpFixtures, this starts with no company and no branch.
     *
     * @param  list<string>  $permissions
     */
    private function actingWithoutBranch(array $permissions): void
    {
        $user = User::factory()->create(['default_branch_id' => null]);
        $role = Role::query()->create(['code' => 'test_'.Str::lower(Str::random(8)), 'name' => 'Test role', 'is_system' => false]);
        $role->permissions()->sync(Permission::query()->whereIn('code', $permissions)->pluck('id'));
        $user->roles()->attach($role->id);
        app(PermissionResolver::class)->flush();
        Sanctum::actingAs($user);
    }

    public function test_company_is_null_until_created_and_then_branches_can_be_added(): void
    {
        $this->actingWithoutBranch(['settings.manage', 'master_data.lookups.view', 'master_data.categories.manage']);

        $this->getJson('/api/v1/master-data/company')->assertOk()->assertJsonPath('data', null);
        $this->postJson('/api/v1/master-data/branches', ['code' => 'HO', 'name' => 'Head Office'])
            ->assertStatus(422)->assertJsonPath('error.code', 'COMPANY_NOT_CONFIGURED');

        $this->postJson('/api/v1/master-data/company', ['legal_name' => 'Rasamuthu Food (Pvt) Ltd'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'CMP-01')
            ->assertJsonPath('data.base_currency_code', 'LKR');
        $this->assertAudited('company_created');

        $this->postJson('/api/v1/master-data/company', ['code' => 'X', 'legal_name' => 'Second'])
            ->assertStatus(409)->assertJsonPath('error.code', 'COMPANY_ALREADY_EXISTS');

        $this->patchJson('/api/v1/master-data/company', ['trading_name' => 'Rasamuthu Food', 'phone' => '0112345678'])
            ->assertOk()->assertJsonPath('data.trading_name', 'Rasamuthu Food');
        $this->assertAudited('company_updated');

        $this->postJson('/api/v1/master-data/branches', ['name' => 'Head Office', 'is_head_office' => true])
            ->assertCreated()->assertJsonPath('data.code', 'BR-001')->assertJsonPath('data.is_head_office', true);
        $this->postJson('/api/v1/master-data/branches', ['code' => 'BR-002', 'name' => 'Badulla'])->assertCreated();
        $this->postJson('/api/v1/master-data/branches', ['name' => 'Bandarawela'])
            ->assertCreated()->assertJsonPath('data.code', 'BR-003');
    }

    public function test_lookup_permission_can_read_but_not_change_the_company(): void
    {
        $this->actingWithoutBranch(['master_data.lookups.view']);

        $this->getJson('/api/v1/master-data/company')->assertOk();
        $this->postJson('/api/v1/master-data/company', ['code' => 'RSM', 'legal_name' => 'X'])->assertForbidden();
        $this->patchJson('/api/v1/master-data/company', ['legal_name' => 'X'])->assertForbidden();
    }

    public function test_create_company_command_creates_company_and_head_office(): void
    {
        $this->artisan('erp:create-company', [
            '--code' => 'RSM',
            '--legal-name' => 'Rasamuthu Food (Pvt) Ltd',
            '--city' => 'Badulla',
            '--head-office' => 'HO',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertSame('RSM', Company::query()->value('code'));
        $branch = Branch::query()->where('code', 'HO')->firstOrFail();
        $this->assertTrue($branch->is_head_office);
        $this->assertSame('Badulla', $branch->city);

        $this->artisan('erp:create-company', ['--code' => 'X', '--legal-name' => 'X', '--no-interaction' => true])->assertFailed();
    }

    public function test_product_category_code_is_generated_when_omitted(): void
    {
        $this->actingWithoutBranch(['master_data.categories.manage', 'master_data.products.view']);

        $this->postJson('/api/v1/master-data/product-categories', ['name' => 'Spices'])
            ->assertCreated()->assertJsonPath('data.code', 'CAT-0001');
        $this->postJson('/api/v1/master-data/product-categories', ['name' => 'Rice'])
            ->assertCreated()->assertJsonPath('data.code', 'CAT-0002');
    }
}

<?php

namespace Tests\Feature\MasterData;

use App\Modules\Core\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class BranchAndLookupApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_branches_belong_to_the_single_company_and_only_one_is_head_office(): void
    {
        $this->actingWithPermissions(['settings.manage', 'master_data.lookups.view']);

        $id = $this->postJson('/api/v1/master-data/branches', ['code' => 'BDL', 'name' => 'Badulla', 'city' => 'Badulla'])
            ->assertCreated()->assertJsonPath('data.is_head_office', false)->json('data.id');
        $this->assertSame($this->company->id, (int) Branch::query()->where('ulid', $id)->value('company_id'));

        $this->patchJson("/api/v1/master-data/branches/{$id}", ['is_head_office' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'HEAD_OFFICE_EXISTS');
        $this->postJson("/api/v1/master-data/branches/{$this->branch->ulid}/deactivate")
            ->assertStatus(409)->assertJsonPath('error.code', 'HEAD_OFFICE_CANNOT_BE_DEACTIVATED');
        $this->postJson("/api/v1/master-data/branches/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

        $this->getJson('/api/v1/master-data/branches?is_active=1')->assertOk()->assertJsonCount(1, 'data');
        $this->assertAudited('branch_created');
        $this->assertAudited('branch_deactivated');
    }

    public function test_lookup_permission_does_not_allow_branch_changes(): void
    {
        $this->actingWithPermissions(['master_data.lookups.view']);

        $this->getJson('/api/v1/master-data/branches')->assertOk();
        $this->postJson('/api/v1/master-data/branches', ['code' => 'X', 'name' => 'X'])->assertForbidden();
    }

    public function test_lookups_expose_public_ids_and_type_specific_attributes(): void
    {
        $this->actingWithPermissions(['master_data.lookups.view']);
        $this->salesRouteId('R01');
        DB::table('customer_categories')->insert(['ulid' => (string) Str::ulid(), 'code' => 'RETAIL', 'name' => 'Retail shops', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson('/api/v1/master-data/payment-terms?search=CR3')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'CR30')
            ->assertJsonPath('data.0.due_days', 30)
            ->assertJsonPath('data.0.is_credit', true)
            ->assertJsonMissingPath('data.0.ulid');
        $this->getJson('/api/v1/master-data/price-lists')->assertOk()->assertJsonPath('data.0.currency_code', 'LKR');
        $this->getJson('/api/v1/master-data/tax-categories')->assertOk()->assertJsonPath('data.0.id', fn (string $id): bool => strlen($id) === 26);
        $this->getJson('/api/v1/master-data/customer-categories')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/master-data/sales-routes?branch_id='.$this->branch->ulid)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_unique_index_violation_is_reported_as_409_not_500(): void
    {
        Route::middleware('api')->get('/api/v1/__test-duplicate', function (): void {
            DB::table('branches')->insert(['ulid' => (string) Str::ulid(), 'company_id' => $this->company->id, 'code' => 'HO', 'name' => 'Duplicate']);
        });

        $this->getJson('/api/v1/__test-duplicate')->assertStatus(409)->assertJsonPath('error.code', 'DUPLICATE_RECORD');
    }
}

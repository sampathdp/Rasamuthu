<?php

namespace Tests\Feature\MasterData;

use App\Modules\Sales\Models\FreeIssueScheme;
use Tests\Concerns\BuildsErpFixtures;
use Tests\Concerns\BuildsMasterDataFixtures;
use Tests\Concerns\UsesSeededDatabase;
use Tests\TestCase;

class ProductFreeIssueApiTest extends TestCase
{
    use BuildsErpFixtures, BuildsMasterDataFixtures, UsesSeededDatabase;

    private const MANAGE = ['master_data.products.view', 'master_data.products.update', 'master_data.products.deactivate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpErp();
    }

    public function test_rule_is_set_changed_and_removed_on_the_product(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'sales.free_issue.create']);
        $product = $this->product();
        $url = "/api/v1/master-data/products/{$product->ulid}";

        $this->patchJson($url, ['free_issue' => ['buy_quantity' => '10', 'free_quantity' => '1']])
            ->assertOk()
            ->assertJsonPath('data.free_issue.buy_quantity', '10.0000')
            ->assertJsonPath('data.free_issue.free_quantity', '1.0000')
            ->assertJsonPath('data.free_issue.free_product.id', $product->ulid)
            ->assertJsonPath('data.free_issue.valid_to', null);

        $this->patchJson($url, ['free_issue' => ['buy_quantity' => '12', 'free_quantity' => '2']])
            ->assertOk()
            ->assertJsonPath('data.free_issue.buy_quantity', '12.0000');
        // The old rule is ended, not rewritten: a phone may have printed it.
        $this->assertSame(1, FreeIssueScheme::query()->where('product_id', $product->id)->where('is_active', true)->count());
        $this->assertSame(2, FreeIssueScheme::query()->where('product_id', $product->id)->count());

        // Editing other fields leaves the rule alone.
        $this->patchJson($url, ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.free_issue.free_quantity', '2.0000');

        $this->patchJson($url, ['free_issue' => null])->assertOk()->assertJsonPath('data.free_issue', null);
        $this->assertSame(0, FreeIssueScheme::query()->where('product_id', $product->id)->where('is_active', true)->count());
    }

    public function test_free_product_can_be_another_product_which_then_cannot_be_archived(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'sales.free_issue.create']);
        $product = $this->product();
        $gift = $this->product();

        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", [
            'free_issue' => ['buy_quantity' => '10', 'free_quantity' => '1', 'free_product_id' => $gift->ulid],
        ])->assertOk()->assertJsonPath('data.free_issue.free_product.id', $gift->ulid);

        $this->deleteJson("/api/v1/master-data/products/{$gift->ulid}")->assertStatus(409)->assertJsonPath('error.code', 'RECORD_IN_USE');
        $this->deleteJson("/api/v1/master-data/products/{$product->ulid}")->assertOk();
        $this->deleteJson("/api/v1/master-data/products/{$gift->ulid}")->assertOk();
    }

    public function test_invalid_rules_are_rejected(): void
    {
        $this->actingWithPermissions([...self::MANAGE, 'sales.free_issue.create']);
        $url = "/api/v1/master-data/products/{$this->product()->ulid}";

        $this->patchJson($url, ['free_issue' => ['buy_quantity' => '0', 'free_quantity' => '1']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['free_issue.buy_quantity'], 'error.details');
        $this->patchJson($url, ['free_issue' => ['buy_quantity' => '10', 'free_quantity' => '1', 'valid_from' => '2027-02-01', 'valid_to' => '2027-01-01']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'FREE_ISSUE_DATES_INVALID');
    }

    public function test_setting_a_rule_needs_the_free_issue_permission(): void
    {
        $this->actingWithPermissions(self::MANAGE);
        $product = $this->product();

        $this->patchJson("/api/v1/master-data/products/{$product->ulid}", ['free_issue' => ['buy_quantity' => '10', 'free_quantity' => '1']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['free_issue'], 'error.details');
        $this->assertSame(0, FreeIssueScheme::query()->count());
    }
}

<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\User;
use App\Models\ShopBranchIntegration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopBranchApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_branch_identity_requires_authentication(): void
    {
        $this->withHeaders($this->commonwealthHeaders())
            ->getJson('/api/integrations/shop-branch')
            ->assertUnauthorized();
    }

    public function test_authenticated_shop_can_confirm_accepted_accounting_branch(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $branch = $this->createBranch();
        $integration = $this->createIntegration($branch);

        $this->withHeaders($this->commonwealthHeaders())
            ->getJson('/api/integrations/shop-branch')
            ->assertOk()
            ->assertExactJson([
                'accepted' => true,
                'integration_id' => $integration->id,
                'source_key' => 'bakingstore-branch-1',
                'display_name' => 'MDR Commonwealth',
                'external_branch_id' => 5,
                'accounting_branch' => [
                    'id' => $branch->id,
                    'code' => 'MDR-COMMONWEALTH',
                    'name' => 'MDR Commonwealth',
                ],
            ]);
    }

    public function test_unmapped_shop_branch_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->createIntegration($this->createBranch());

        $this->withHeaders([
            'X-Accounting-Source' => 'bakingstore-branch-1',
            'X-External-Branch-Id' => '999',
        ])->getJson('/api/integrations/shop-branch')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('external_branch');
    }

    public function test_shop_branch_identity_requires_both_identity_headers(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/integrations/shop-branch')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'X-Accounting-Source and X-External-Branch-Id are required.');
    }

    private function commonwealthHeaders(): array
    {
        return [
            'X-Accounting-Source' => 'bakingstore-branch-1',
            'X-External-Branch-Id' => '5',
        ];
    }

    private function createBranch(): Branch
    {
        $inventory = ChartAccount::create(['code' => 'COMMONWEALTH-INV', 'name' => 'Commonwealth inventory', 'type' => 'asset']);
        $dueFrom = ChartAccount::create(['code' => 'COMMONWEALTH-DF', 'name' => 'Commonwealth due from', 'type' => 'asset']);
        $dueTo = ChartAccount::create(['code' => 'COMMONWEALTH-DT', 'name' => 'Commonwealth due to', 'type' => 'liability']);

        return Branch::create([
            'code' => 'MDR-COMMONWEALTH',
            'name' => 'MDR Commonwealth',
            'inventory_account_id' => $inventory->id,
            'due_from_account_id' => $dueFrom->id,
            'due_to_account_id' => $dueTo->id,
            'legacy_source' => 'bakingstore-branch-1.shop',
            'legacy_id' => 5,
            'is_active' => true,
        ]);
    }

    private function createIntegration(Branch $branch): ShopBranchIntegration
    {
        return ShopBranchIntegration::create([
            'branch_id' => $branch->id,
            'source_key' => 'bakingstore-branch-1',
            'display_name' => 'MDR Commonwealth',
            'external_branch_id' => 5,
            'is_active' => true,
        ]);
    }
}

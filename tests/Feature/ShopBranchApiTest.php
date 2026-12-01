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
                    'name' => 'MDR COMMONWEALTH',
                ],
            ]);
    }

    public function test_active_shop_branch_list_comes_only_from_integration_mappings(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $commonwealth = $this->createBranch();
        $caloocan = $this->createCaloocanBranch();
        $unmapped = $this->createBranch('UNMAPPED', 'Unmapped Branch');
        $this->createIntegration($commonwealth);
        ShopBranchIntegration::create([
            'branch_id' => $caloocan->id,
            'source_key' => 'bakingstore-branch-2',
            'display_name' => 'MDR Caloocan',
            'external_branch_id' => 8,
            'is_active' => true,
        ]);

        $this->getJson('/api/integrations/shop-branches')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $caloocan->id)
            ->assertJsonPath('0.source_key', 'bakingstore-branch-2')
            ->assertJsonPath('0.external_branch_id', 8)
            ->assertJsonPath('1.id', $commonwealth->id)
            ->assertJsonMissing(['id' => $unmapped->id]);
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

    private function createBranch(string $suffix = 'COMMONWEALTH', string $name = 'MDR Commonwealth'): Branch
    {
        $inventory = ChartAccount::create(['code' => $suffix.'-INV', 'name' => $name.' inventory', 'type' => 'asset']);
        $dueFrom = ChartAccount::create(['code' => $suffix.'-DF', 'name' => $name.' due from', 'type' => 'asset']);
        $dueTo = ChartAccount::create(['code' => $suffix.'-DT', 'name' => $name.' due to', 'type' => 'liability']);

        return Branch::create([
            'code' => 'MDR-'.$suffix,
            'name' => $name,
            'inventory_account_id' => $inventory->id,
            'due_from_account_id' => $dueFrom->id,
            'due_to_account_id' => $dueTo->id,
            'legacy_source' => $suffix === 'COMMONWEALTH'
                ? 'bakingstore-branch-1.shop'
                : ($suffix === 'CALOOCAN' ? 'bakingstore-branch-2.shop' : null),
            'legacy_id' => $suffix === 'COMMONWEALTH' ? 5 : ($suffix === 'CALOOCAN' ? 8 : null),
            'is_active' => true,
        ]);
    }

    private function createCaloocanBranch(): Branch
    {
        return $this->createBranch('CALOOCAN', 'MDR Caloocan');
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

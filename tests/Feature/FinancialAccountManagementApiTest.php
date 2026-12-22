<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountApplication;
use App\Models\FinancialAccountApplicationType;
use App\Models\FinancialInstitution;
use App\Models\User;
use App\Models\UserAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialAccountManagementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_name_stores_only_the_product_name_without_the_institution_prefix(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $institution = FinancialInstitution::create(['code' => 'BDO', 'name' => 'BDO']);

        $response = $this->postJson('/api/financial-accounts', [
            'is_company_wide' => true,
            'financial_institution_id' => $institution->id,
            'kind' => 'checking_account',
            'name' => 'BDO - BDO Checking Account',
            'account_number' => '12345794',
            'currency' => 'PHP',
        ])->assertCreated()
            ->assertJsonPath('name', 'Checking Account')
            ->assertJsonPath('institution.name', 'BDO');

        $this->assertDatabaseHas('financial_accounts', [
            'id' => $response->json('id'),
            'name' => 'Checking Account',
            'financial_institution_id' => $institution->id,
        ]);
    }

    public function test_account_name_uses_a_clear_kind_fallback_when_it_only_repeats_the_institution(): void
    {
        $institution = FinancialInstitution::create(['code' => 'UNIONBANK', 'name' => 'UnionBank']);
        $ledger = ChartAccount::create([
            'code' => 'UNIONBANK-CARD',
            'name' => 'UnionBank card payable',
            'type' => 'liability',
        ]);

        $account = FinancialAccount::create([
            'is_company_wide' => true,
            'financial_institution_id' => $institution->id,
            'chart_account_id' => $ledger->id,
            'kind' => 'credit_card',
            'name' => 'UnionBank - UNIONBANK',
            'currency' => 'PHP',
            'credit_limit' => 50000,
        ]);

        $this->assertSame('Credit Card', $account->name);
    }

    public function test_employee_can_edit_one_account_detail_without_resending_initialization_data(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $branch = $this->createBranch();
        $account = $this->createBankAccount([
            'owner_branch_id' => $branch->id,
            'is_company_wide' => false,
        ]);
        $account->accessibleBranches()->attach($branch);

        $this->getJson("/api/financial-accounts/{$account->id}")
            ->assertOk()
            ->assertJsonPath('branch.id', $branch->id)
            ->assertJsonPath('branch.code', $branch->code)
            ->assertJsonPath('branch.name', $branch->name)
            ->assertJsonPath('branch_ids', [$branch->id]);

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'name' => 'Updated Payroll Account',
        ])->assertOk()
            ->assertJsonPath('name', 'Updated Payroll Account')
            ->assertJsonPath('masked_account_number', '•••• 7890')
            ->assertJsonPath('chart_account.id', $account->chart_account_id)
            ->assertJsonPath('chart_account.name', 'Bank Account — Updated Payroll Account •••• 7890');

        $this->assertDatabaseHas('financial_accounts', [
            'id' => $account->id,
            'name' => 'Updated Payroll Account',
            'credit_limit' => null,
        ]);
        $this->assertDatabaseHas('financial_account_branch_access', [
            'financial_account_id' => $account->id,
            'branch_id' => $branch->id,
        ]);
    }

    public function test_branch_access_is_created_and_updated_with_a_financial_account(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $branchOne = $this->createBranch('B1', 'Branch One');
        $branchTwo = $this->createBranch('B2', 'Branch Two');
        $institution = FinancialInstitution::create(['code' => 'ACCESS-BANK', 'name' => 'Access Bank']);

        $response = $this->postJson('/api/financial-accounts', [
            'owner_branch_id' => $branchOne->id,
            'is_company_wide' => false,
            'branch_ids' => [$branchOne->id, $branchTwo->id],
            'financial_institution_id' => $institution->id,
            'kind' => 'bank_account',
            'name' => 'Restricted Bank',
            'account_number' => '99887766',
            'currency' => 'PHP',
        ])->assertCreated()
            ->assertJsonPath('branch_ids', [$branchOne->id, $branchTwo->id])
            ->assertJsonPath('chart_account.code', 'FINACC-000001')
            ->assertJsonPath('chart_account.name', 'Bank Account — Restricted Bank •••• 7766')
            ->assertJsonPath('chart_account.type', 'asset');

        $accountId = $response->json('id');
        $this->assertDatabaseHas('financial_account_branch_access', [
            'financial_account_id' => $accountId,
            'branch_id' => $branchOne->id,
        ]);
        $this->assertDatabaseHas('financial_account_branch_access', [
            'financial_account_id' => $accountId,
            'branch_id' => $branchTwo->id,
        ]);

        $this->patchJson("/api/financial-accounts/{$accountId}", [
            'owner_branch_id' => $branchTwo->id,
            'branch_ids' => [$branchTwo->id],
        ])->assertOk()
            ->assertJsonPath('branch_ids', [$branchTwo->id]);

        $this->assertDatabaseMissing('financial_account_branch_access', [
            'financial_account_id' => $accountId,
            'branch_id' => $branchOne->id,
        ]);
    }

    public function test_employee_can_edit_all_credit_card_initialization_fields(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $institution = FinancialInstitution::create(['code' => 'NEWBANK', 'name' => 'New Bank']);
        $account = $this->createBankAccount();
        $ledgerId = $account->chart_account_id;
        $holder = UserAccount::firstWhere('code', 'EXAMPLE-COMPANY');

        $response = $this->putJson("/api/financial-accounts/{$account->id}", [
            'is_company_wide' => true,
            'financial_institution_id' => $institution->id,
            'kind' => 'credit_card',
            'name' => 'Corporate Rewards Card',
            'account_number' => '5555 4444 3333 2222',
            'account_holder' => $holder->id,
            'description' => 'Primary employee expense card',
            'currency' => 'usd',
            'credit_limit' => 250000,
            'statement_day' => 15,
            'due_day' => 5,
            'buffer_days' => 3,
            'usable_for_receipts' => false,
            'usable_for_payments' => true,
            'is_active' => true,
            'application_ids' => [$this->applicationTypeId('expense_payment')],
        ])->assertOk()
            ->assertJsonPath('kind', 'credit_card')
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('credit_limit', '250000.0000')
            ->assertJsonPath('available_balance', '250000.0000')
            ->assertJsonPath('account_holder', $holder->id)
            ->assertJsonPath('user_account.name', 'Example Company')
            ->assertJsonPath('masked_account_number', '•••• 2222')
            ->assertJsonPath('chart_account.id', $ledgerId)
            ->assertJsonPath('chart_account.code', 'FINACC-000001')
            ->assertJsonPath('chart_account.name', 'Credit Card Payable — Corporate Rewards Card •••• 2222')
            ->assertJsonPath('chart_account.type', 'liability')
            ->assertJsonPath('default_debit_account.code', 'CCEXP-000001')
            ->assertJsonPath('default_debit_account.name', 'Credit Card Charges — Corporate Rewards Card •••• 2222')
            ->assertJsonPath('default_debit_account.type', 'expense')
            ->assertJsonPath('usable_for_receipts', false)
            ->assertJsonPath('usable_for_payments', false)
            ->assertJsonMissingPath('account_number');

        $this->assertSame('5555444433332222', $account->fresh()->account_number);
        $this->assertDatabaseHas('financial_account_applications', [
            'financial_account_id' => $account->id,
            'application_id' => $this->applicationTypeId('expense_payment'),
            'source' => 'manual',
        ]);
    }

    public function test_account_name_is_optional_when_an_account_holder_is_selected(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $account = $this->createBankAccount();
        $holder = UserAccount::firstWhere('code', 'EXAMPLE-COMPANY');

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'name' => '',
            'account_holder' => $holder->id,
        ])->assertOk()
            ->assertJsonPath('name', 'Bank Account')
            ->assertJsonPath('account_holder', $holder->id)
            ->assertJsonPath('user_account.name', 'Example Company');

        $this->assertSame('Bank Account', $account->fresh()->name);
    }

    public function test_full_edit_keeps_a_stored_account_number_without_decrypting_legacy_ciphertext(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $account = $this->createBankAccount();

        DB::table('financial_accounts')->where('id', $account->id)->update([
            'account_number' => 'ciphertext-from-another-application-key',
        ]);

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'kind' => 'bank_account',
            'name' => 'Updated Account',
        ])->assertOk()
            ->assertJsonPath('name', 'Updated Account')
            ->assertJsonPath('masked_account_number', '•••• 7890');

        $this->assertSame(
            'ciphertext-from-another-application-key',
            DB::table('financial_accounts')->where('id', $account->id)->value('account_number')
        );

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'kind' => 'bank_account',
            'name' => 'Updated Account',
            'account_number' => '1234567890',
        ])->assertOk()
            ->assertJsonPath('masked_account_number', '•••• 7890');

        $this->assertSame('1234567890', $account->fresh()->account_number);
    }

    public function test_restricted_account_requires_branch_access_when_scope_is_changed(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $account = $this->createBankAccount();

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'is_company_wide' => false,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('branch_ids');
    }

    public function test_application_ids_can_be_updated(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $account = $this->createBankAccount();
        $customerReceiptId = $this->applicationTypeId('customer_receipt');
        $expensePaymentId = $this->applicationTypeId('expense_payment');

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'application_ids' => [$customerReceiptId, $expensePaymentId],
        ])->assertOk()
            ->assertJsonPath('applications.0.application_id', $customerReceiptId)
            ->assertJsonPath('applications.1.application_id', $expensePaymentId)
            ->assertJsonMissingPath('applications.0.application');

        $this->assertDatabaseHas('financial_account_applications', [
            'financial_account_id' => $account->id,
            'application_id' => $this->applicationTypeId('customer_receipt'),
        ]);

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'application_ids' => [$this->applicationTypeId('account_transfer')],
        ])->assertUnprocessable()->assertJsonValidationErrors('application_ids.0');
    }

    public function test_credit_limit_edit_can_round_trip_an_existing_legacy_application(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $account = $this->createBankAccount([
            'kind' => 'credit_card',
            'credit_limit' => 300000,
            'statement_day' => 3,
            'due_day' => 26,
        ]);
        $legacyApplication = $account->applications()->create([
            'application' => FinancialAccountApplication::UNCLASSIFIED,
            'source' => 'legacy_import',
        ]);

        $this->patchJson("/api/financial-accounts/{$account->id}", [
            'credit_limit' => 400000,
            'application_ids' => [$legacyApplication->application_id],
        ])->assertOk()
            ->assertJsonPath('credit_limit', '400000.0000');

        $this->assertDatabaseHas('financial_account_applications', [
            'id' => $legacyApplication->id,
            'financial_account_id' => $account->id,
            'application_id' => $this->applicationTypeId(FinancialAccountApplication::UNCLASSIFIED),
            'source' => 'legacy_import',
        ]);
    }

    public function test_employee_can_list_active_financial_account_application_types(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/financial-account-application-types')
            ->assertOk()
            ->assertJsonCount(5)
            ->assertJsonPath('0.code', FinancialAccountApplication::CUSTOMER_RECEIPT)
            ->assertJsonPath('0.name', 'Online order payments')
            ->assertJsonPath('0.direction', 'incoming')
            ->assertJsonPath('0.supports_incoming', true)
            ->assertJsonPath('0.supports_outgoing', false)
            ->assertJsonMissing(['code' => FinancialAccountApplication::UNCLASSIFIED]);

        $this->getJson('/api/financial-account-application-types?active=0')
            ->assertOk()
            ->assertJsonCount(10)
            ->assertJsonFragment(['code' => FinancialAccountApplication::UNCLASSIFIED])
            ->assertJsonFragment(['code' => FinancialAccountApplication::ACCOUNT_TRANSFER]);

        $this->getJson('/api/financial-account-application-types?direction=incoming')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment(['code' => FinancialAccountApplication::CUSTOMER_RECEIPT])
            ->assertJsonMissing(['code' => FinancialAccountApplication::EXPENSE_PAYMENT]);

        $this->getJson('/api/financial-account-application-types?direction=outgoing')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonFragment(['code' => FinancialAccountApplication::CUSTOMER_REFUND])
            ->assertJsonFragment(['code' => FinancialAccountApplication::DELIVERY_PROVIDER_PAYMENT])
            ->assertJsonMissing(['code' => FinancialAccountApplication::CUSTOMER_RECEIPT]);

        $this->getJson('/api/financial-account-application-types?account_type=credit_card')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonFragment(['code' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT])
            ->assertJsonFragment(['code' => FinancialAccountApplication::EXPENSE_PAYMENT]);

        $this->getJson('/api/financial-account-application-types?account_type=checking_account')
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonFragment(['code' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT])
            ->assertJsonFragment(['code' => FinancialAccountApplication::EXPENSE_PAYMENT])
            ->assertJsonFragment(['code' => FinancialAccountApplication::DELIVERY_PROVIDER_PAYMENT]);

        $this->getJson('/api/financial-account-application-types?grouped=1')
            ->assertOk()
            ->assertJsonCount(1, 'incoming')
            ->assertJsonCount(4, 'outgoing')
            ->assertJsonCount(0, 'bidirectional')
            ->assertJsonCount(5, 'all');
    }

    public function test_purchase_order_account_list_includes_an_assigned_credit_card_for_its_branch(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $allowedBranch = $this->createBranch('PO1', 'Purchase Order Branch');
        $otherBranch = $this->createBranch('PO2', 'Other Branch');
        $cardLedger = ChartAccount::create([
            'code' => 'PO-CARD',
            'name' => 'Purchase Order Card Payable',
            'type' => 'liability',
        ]);
        $card = FinancialAccount::create([
            'is_company_wide' => false,
            'chart_account_id' => $cardLedger->id,
            'kind' => 'credit_card',
            'name' => 'Branch Purchase Card',
            'currency' => 'PHP',
            'credit_limit' => 400000,
            'statement_day' => 3,
            'due_day' => 26,
            'usable_for_receipts' => false,
            'usable_for_payments' => false,
            'is_active' => true,
        ]);
        $card->accessibleBranches()->attach($allowedBranch);
        $card->applications()->create([
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'source' => 'manual',
        ]);

        $query = http_build_query([
            'branch_id' => $allowedBranch->id,
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'payments' => 1,
            'active' => 1,
        ]);
        $this->getJson('/api/financial-accounts?'.$query)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $card->id)
            ->assertJsonPath('data.0.usable_for_payments', false)
            ->assertJsonPath('data.0.available_credit', '400000.0000');

        $otherBranchQuery = http_build_query([
            'branch_id' => $otherBranch->id,
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'payments' => 1,
            'active' => 1,
        ]);
        $this->getJson('/api/financial-accounts?'.$otherBranchQuery)
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_financial_account_rejects_a_manually_selected_ledger(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $institution = FinancialInstitution::create(['code' => 'LOCKED-BANK', 'name' => 'Locked Bank']);
        $ledger = ChartAccount::create(['code' => 'MANUAL-LEDGER', 'name' => 'Manual Ledger', 'type' => 'asset']);

        $this->postJson('/api/financial-accounts', [
            'is_company_wide' => true,
            'financial_institution_id' => $institution->id,
            'chart_account_id' => $ledger->id,
            'kind' => 'bank_account',
            'name' => 'Should Not Mix',
            'account_number' => '10101010',
            'currency' => 'PHP',
        ])->assertUnprocessable()->assertJsonValidationErrors('chart_account_id');

        $this->assertDatabaseCount('financial_accounts', 0);
        $this->assertDatabaseHas('chart_accounts', ['id' => $ledger->id, 'name' => 'Manual Ledger']);
    }

    public function test_frontend_temporary_ledger_is_accepted_then_normalized_and_locked(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $institution = FinancialInstitution::create(['code' => 'TEMP-BANK', 'name' => 'Temporary Bank']);
        $temporaryLedger = ChartAccount::create([
            'code' => 'FA-A1B2C3D4E5F6',
            'name' => 'Temporary Payroll Ledger',
            'type' => 'asset',
            'is_postable' => true,
        ]);

        $account = $this->postJson('/api/financial-accounts', [
            'is_company_wide' => true,
            'financial_institution_id' => $institution->id,
            'chart_account_id' => $temporaryLedger->id,
            'kind' => 'bank_account',
            'name' => 'Temporary Payroll',
            'account_number' => '12121212',
            'currency' => 'PHP',
        ])->assertCreated()
            ->assertJsonPath('chart_account_id', $temporaryLedger->id)
            ->assertJsonPath('chart_account.code', 'FINACC-000001')
            ->assertJsonPath('chart_account.name', 'Bank Account — Temporary Payroll •••• 1212')
            ->json();

        $replacement = ChartAccount::create([
            'code' => 'FA-REPLACEMENT1',
            'name' => 'Replacement',
            'type' => 'asset',
        ]);
        $this->patchJson("/api/financial-accounts/{$account['id']}", [
            'chart_account_id' => $replacement->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('chart_account_id');
    }

    public function test_database_prevents_two_financial_accounts_from_sharing_one_ledger(): void
    {
        $account = $this->createBankAccount();

        $this->expectException(QueryException::class);
        FinancialAccount::create([
            'is_company_wide' => true,
            'chart_account_id' => $account->chart_account_id,
            'kind' => 'cash',
            'name' => 'Duplicate Ledger Account',
            'currency' => 'PHP',
        ]);
    }

    private function createBankAccount(array $overrides = []): FinancialAccount
    {
        $holder = UserAccount::firstOrCreate(
            ['code' => 'EXAMPLE-COMPANY'],
            ['type' => 'company', 'name' => 'Example Company', 'is_active' => true]
        );
        $institution = FinancialInstitution::create([
            'code' => 'BANK'.FinancialInstitution::count(),
            'name' => 'Bank '.FinancialInstitution::count(),
        ]);
        $ledger = ChartAccount::create([
            'code' => '1010-'.ChartAccount::count(),
            'name' => 'Bank ledger '.ChartAccount::count(),
            'type' => 'asset',
        ]);

        return FinancialAccount::create(array_merge([
            'is_company_wide' => true,
            'financial_institution_id' => $institution->id,
            'chart_account_id' => $ledger->id,
            'kind' => 'bank_account',
            'name' => 'Payroll Account',
            'account_number' => '1234567890',
            'account_holder' => $holder->id,
            'currency' => 'PHP',
            'usable_for_receipts' => true,
            'usable_for_payments' => true,
        ], $overrides));
    }

    private function applicationTypeId(string $code): int
    {
        return (int) FinancialAccountApplicationType::where('code', $code)->value('id');
    }

    private function createBranch(string $code = 'MAIN', string $name = 'Main'): Branch
    {
        $inventory = ChartAccount::create(['code' => $code.'-INV', 'name' => $name.' inventory', 'type' => 'asset']);
        $dueFrom = ChartAccount::create(['code' => $code.'-DF', 'name' => $name.' due from', 'type' => 'asset']);
        $dueTo = ChartAccount::create(['code' => $code.'-DT', 'name' => $name.' due to', 'type' => 'liability']);

        return Branch::create([
            'code' => $code,
            'name' => $name,
            'inventory_account_id' => $inventory->id,
            'due_from_account_id' => $dueFrom->id,
            'due_to_account_id' => $dueTo->id,
            'is_active' => true,
        ]);
    }
}

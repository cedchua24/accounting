<?php

namespace Tests\Feature;

use App\Models\ChartAccount;
use App\Models\Cheque;
use App\Models\FinancialAccount;
use App\Models\FinancialInstitution;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChequeApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 10:00:00');
        Sanctum::actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_issued_cheque_can_be_created_and_monitored(): void
    {
        $account = $this->checkingAccount();

        $this->postJson('/api/cheques', [
            'cheque_number' => 'CHK-1001',
            'financial_account_id' => $account->id,
            'issue_date' => '2026-10-01',
            'due_date' => '2026-11-01',
            'currency' => 'php',
            'amount' => 1250.50,
            'notes' => 'Supplier payment',
        ])->assertCreated()
            ->assertJsonPath('cheque_number', 'CHK-1001')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('monitoring_status', 'overdue')
            ->assertJsonPath('is_overdue', true)
            ->assertJsonPath('days_until_due', -1)
            ->assertJsonPath('currency', 'PHP');

        $this->assertDatabaseHas('cheques', [
            'cheque_number' => 'CHK-1001',
            'status' => 'pending',
            'created_by' => auth()->id(),
        ]);
    }

    public function test_cheques_can_be_filtered_by_due_and_payment_status(): void
    {
        $account = $this->checkingAccount();
        $this->cheque($account, ['cheque_number' => 'OVERDUE', 'due_date' => '2026-11-01']);
        $this->cheque($account, ['cheque_number' => 'TODAY', 'due_date' => '2026-11-02']);
        $this->cheque($account, ['cheque_number' => 'PAID', 'due_date' => '2026-10-25', 'status' => 'paid', 'payment_date' => '2026-10-25']);

        $this->getJson('/api/cheques?status=overdue')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cheque_number', 'OVERDUE');

        $this->getJson('/api/cheques?status=paid')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cheque_number', 'PAID')
            ->assertJsonPath('data.0.monitoring_status', 'paid');

        $this->getJson('/api/cheques?status=outstanding&due_to=2026-11-02')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_an_outstanding_cheque_can_be_marked_paid(): void
    {
        $cheque = $this->cheque($this->checkingAccount(), ['due_date' => '2026-11-05']);

        $this->postJson("/api/cheques/{$cheque->id}/mark-paid", [
            'payment_date' => '2026-11-02',
            'notes' => 'Cleared by bank',
        ])->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('payment_date', '2026-11-02T00:00:00.000000Z')
            ->assertJsonPath('monitoring_status', 'paid')
            ->assertJsonPath('is_overdue', false)
            ->assertJsonPath('days_until_due', null);

        $this->postJson("/api/cheques/{$cheque->id}/mark-paid", [
            'payment_date' => '2026-11-02',
        ])->assertStatus(409);
    }

    public function test_cheque_summary_reports_due_and_outstanding_amounts(): void
    {
        $account = $this->checkingAccount();
        $this->cheque($account, ['cheque_number' => 'OVERDUE', 'due_date' => '2026-11-01', 'amount' => 100]);
        $this->cheque($account, ['cheque_number' => 'TODAY', 'due_date' => '2026-11-02', 'amount' => 200]);
        $this->cheque($account, ['cheque_number' => 'FUTURE', 'due_date' => '2026-11-10', 'amount' => 300]);
        $this->cheque($account, ['cheque_number' => 'PAID', 'status' => 'paid', 'payment_date' => '2026-10-30', 'amount' => 400]);

        $this->getJson('/api/cheques/summary')
            ->assertOk()
            ->assertJsonPath('as_of', '2026-11-02')
            ->assertJsonPath('counts.overdue', 1)
            ->assertJsonPath('counts.due_today', 1)
            ->assertJsonPath('counts.upcoming', 1)
            ->assertJsonPath('counts.paid', 1)
            ->assertJsonPath('outstanding_by_currency.0.currency', 'PHP')
            ->assertJsonPath('outstanding_by_currency.0.cheque_count', 3)
            ->assertJsonPath('outstanding_by_currency.0.amount', '600.0000');
    }

    public function test_issued_cheques_require_a_checking_account(): void
    {
        $ledger = ChartAccount::create(['code' => 'BANK-ASSET', 'name' => 'Bank asset', 'type' => 'asset']);
        $bankAccount = FinancialAccount::create([
            'name' => 'Savings', 'kind' => 'bank_account', 'currency' => 'PHP',
            'chart_account_id' => $ledger->id, 'is_company_wide' => true,
        ]);

        $this->postJson('/api/cheques', [
            'cheque_number' => 'INVALID',
            'financial_account_id' => $bankAccount->id,
            'issue_date' => '2026-11-01', 'due_date' => '2026-11-10',
            'currency' => 'PHP', 'amount' => 100,
        ])->assertUnprocessable()->assertJsonValidationErrors('financial_account_id');
    }

    public function test_received_cheque_direction_is_not_accepted(): void
    {
        $this->postJson('/api/cheques', [
            'direction' => 'received',
            'cheque_number' => 'INCOMING',
            'financial_account_id' => $this->checkingAccount()->id,
            'issue_date' => '2026-11-01',
            'due_date' => '2026-11-10',
            'currency' => 'PHP',
            'amount' => 100,
        ])->assertUnprocessable()->assertJsonValidationErrors('direction');
    }

    public function test_banks_list_summarizes_outstanding_cheque_dues(): void
    {
        $bdo = $this->checkingAccount('BDO', 'BDO Operating');
        $bpi = $this->checkingAccount('BPI', 'BPI Payroll');
        $this->cheque($bdo, ['cheque_number' => 'BDO-OVERDUE', 'due_date' => '2026-11-01', 'amount' => 100]);
        $this->cheque($bdo, ['cheque_number' => 'BDO-TODAY', 'due_date' => '2026-11-02', 'amount' => 200]);
        $this->cheque($bdo, ['cheque_number' => 'BDO-PAID', 'status' => 'paid', 'payment_date' => '2026-11-01', 'amount' => 999]);
        $this->cheque($bpi, ['cheque_number' => 'BPI-FUTURE', 'due_date' => '2026-11-10', 'amount' => 300]);

        $this->getJson('/api/cheques/banks')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.institution.name', 'BDO')
            ->assertJsonPath('data.0.outstanding_count', 2)
            ->assertJsonPath('data.0.overdue_count', 1)
            ->assertJsonPath('data.0.due_today_count', 1)
            ->assertJsonPath('data.0.outstanding_amount', '300.0000')
            ->assertJsonPath('data.0.nearest_due_date', '2026-11-01')
            ->assertJsonPath('data.1.institution.name', 'BPI');
    }

    public function test_clicking_a_bank_account_lists_all_its_due_cheques(): void
    {
        $selected = $this->checkingAccount('BDO', 'BDO Operating');
        $other = $this->checkingAccount('BPI', 'BPI Payroll');
        $this->cheque($selected, ['cheque_number' => 'OVERDUE', 'due_date' => '2026-11-01', 'amount' => 100]);
        $this->cheque($selected, ['cheque_number' => 'FUTURE', 'due_date' => '2026-11-10', 'amount' => 200]);
        $this->cheque($selected, ['cheque_number' => 'PAID', 'status' => 'paid', 'payment_date' => '2026-11-01']);
        $this->cheque($other, ['cheque_number' => 'OTHER-BANK']);

        $this->getJson("/api/cheques/banks/{$selected->id}/dues")
            ->assertOk()
            ->assertJsonPath('bank_account.id', $selected->id)
            ->assertJsonPath('due_status', 'outstanding')
            ->assertJsonPath('total_due_amount', '300.0000')
            ->assertJsonCount(2, 'cheques.data')
            ->assertJsonPath('cheques.data.0.cheque_number', 'OVERDUE')
            ->assertJsonPath('cheques.data.1.cheque_number', 'FUTURE');

        $this->getJson("/api/cheques/banks/{$selected->id}/dues?due_status=overdue")
            ->assertOk()
            ->assertJsonCount(1, 'cheques.data')
            ->assertJsonPath('cheques.data.0.cheque_number', 'OVERDUE');
    }

    private function checkingAccount(?string $institutionName = null, string $accountName = 'Operating Checking'): FinancialAccount
    {
        $ledger = ChartAccount::create([
            'code' => 'CHECKING-'.ChartAccount::count(),
            'name' => 'Checking '.ChartAccount::count(),
            'type' => 'asset',
        ]);

        $institution = $institutionName ? FinancialInstitution::create([
            'code' => $institutionName.'-'.FinancialInstitution::count(),
            'name' => $institutionName,
            'type' => 'bank',
        ]) : null;

        return FinancialAccount::create([
            'name' => $accountName, 'kind' => 'checking_account', 'currency' => 'PHP',
            'financial_institution_id' => $institution?->id,
            'chart_account_id' => $ledger->id, 'is_company_wide' => true,
        ]);
    }

    private function cheque(FinancialAccount $account, array $overrides = []): Cheque
    {
        static $sequence = 0;
        $sequence++;

        return Cheque::create(array_merge([
            'cheque_number' => 'CHK-'.$sequence,
            'financial_account_id' => $account->id,
            'issue_date' => '2026-10-01',
            'due_date' => '2026-12-01',
            'currency' => 'PHP',
            'amount' => 100,
            'status' => 'pending',
        ], $overrides));
    }
}

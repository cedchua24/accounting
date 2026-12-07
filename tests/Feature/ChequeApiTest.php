<?php

namespace Tests\Feature;

use App\Models\ChartAccount;
use App\Models\Cheque;
use App\Models\ExpenseItem;
use App\Models\FinancialAccount;
use App\Models\FinancialInstitution;
use App\Models\Payment;
use App\Models\PaymentMethod;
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

        $this->getJson('/api/cheques?status=paid&payment_from=2026-10-24&payment_to=2026-10-26')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cheque_number', 'PAID');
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

    public function test_an_outstanding_cheque_due_date_can_be_corrected_with_an_audit_record(): void
    {
        $cheque = $this->cheque($this->checkingAccount(), [
            'issue_date' => '2026-11-01',
            'due_date' => '2026-11-05',
        ]);

        $this->patchJson("/api/cheques/{$cheque->id}/due-date", [
            'due_date' => '2026-11-12',
            'reason' => 'Supplier approved a revised clearing date.',
        ])->assertOk()
            ->assertJsonPath('cheque.due_date', '2026-11-12T00:00:00.000000Z')
            ->assertJsonPath('adjustment.old_due_date', '2026-11-05T00:00:00.000000Z')
            ->assertJsonPath('adjustment.new_due_date', '2026-11-12T00:00:00.000000Z')
            ->assertJsonPath('adjustment.reason', 'Supplier approved a revised clearing date.')
            ->assertJsonPath('adjustment.adjusted_by', auth()->id());

        $this->assertDatabaseHas('cheque_due_date_adjustments', [
            'cheque_id' => $cheque->id,
            'reason' => 'Supplier approved a revised clearing date.',
        ]);

        $cheque->update(['status' => 'paid', 'payment_date' => '2026-11-10']);
        $this->patchJson("/api/cheques/{$cheque->id}/due-date", [
            'due_date' => '2026-11-15',
            'reason' => 'Should not be accepted.',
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

    public function test_checking_account_directory_includes_all_accounts_and_account_details(): void
    {
        $selected = $this->checkingAccount('BDO', 'BDO Checking');
        $empty = $this->checkingAccount('BPI', 'BPI Checking');
        $inactive = $this->checkingAccount('Metrobank', 'Inactive Checking');
        $inactive->update(['is_active' => false]);
        $selected->forceFill(['current_balance' => 1250, 'available_balance' => 1250])->saveQuietly();
        $this->cheque($selected, ['cheque_number' => 'OUTSTANDING-1', 'amount' => 400]);
        $this->cheque($selected, [
            'cheque_number' => 'PAID-1',
            'amount' => 250,
            'status' => 'paid',
            'payment_date' => '2026-11-01',
        ]);

        $this->getJson('/api/cheques/checking-accounts')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $empty->id, 'name' => 'Checking'])
            ->assertJsonMissing(['id' => $inactive->id, 'name' => 'Inactive Checking'])
            ->assertJsonFragment([
                'id' => $selected->id,
                'outstanding_cheques_count' => 1,
                'paid_cheques_count' => 1,
                'outstanding_cheques_amount' => '400.0000',
                'money_in_account' => '1250.0000',
            ]);

        $this->getJson("/api/cheques/checking-accounts/{$selected->id}")
            ->assertOk()
            ->assertJsonPath('account.id', $selected->id)
            ->assertJsonPath('account.available_balance', '1250.0000')
            ->assertJsonPath('account.money_in_account', '1250.0000')
            ->assertJsonCount(2, 'cheques')
            ->assertJsonPath('summary.outstanding_count', 1)
            ->assertJsonPath('summary.paid_count', 1)
            ->assertJsonPath('summary.outstanding_amount', '400.0000');
    }

    public function test_cheque_settlement_options_only_include_supported_methods_and_funding_accounts(): void
    {
        $cheque = $this->cheque($this->checkingAccount());
        PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        PaymentMethod::create(['code' => 'EWALLET', 'name' => 'E-Wallet', 'type' => 'e_wallet', 'is_active' => true]);
        PaymentMethod::create(['code' => 'CHEQUE', 'name' => 'Cheque', 'type' => 'cheque', 'is_active' => true]);
        $this->fundingAccount('Petty Cash', 'cash');
        $this->fundingAccount('GCash', 'e_wallet');

        $this->getJson("/api/cheques/{$cheque->id}/settlement-options")
            ->assertOk()
            ->assertJsonCount(2, 'payment_methods')
            ->assertJsonCount(2, 'financial_accounts');
    }

    public function test_cheque_settlement_is_global_and_uses_its_checking_account_balance(): void
    {
        $checking = $this->checkingAccount();
        $checking->forceFill(['current_balance' => 100, 'available_balance' => 100])->saveQuietly();
        $expense = ChartAccount::create(['code' => 'EXP-SUPPLIER', 'name' => 'Supplier expense', 'type' => 'expense']);
        $payment = Payment::create([
            'number' => 'PAY-CHK-1', 'type' => 'purchase_order', 'direction' => 'outflow',
            'offset_account_id' => $expense->id, 'payment_date' => '2026-10-01',
            'currency' => 'PHP', 'amount' => 100, 'status' => 'posted',
        ]);
        $cheque = $this->cheque($checking, ['payment_id' => $payment->id, 'amount' => 100]);
        $cash = $this->fundingAccount('Petty Cash', 'cash', 500);
        $cashMethod = PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        PaymentMethod::create(['code' => 'ONLINE', 'name' => 'Online Transfer', 'type' => 'bank_transfer', 'is_active' => true]);

        $this->postJson("/api/cheques/{$cheque->id}/settle", [
            'settlement_date' => '2026-11-02',
            'payment_method_id' => $cashMethod->id,
            'financial_account_id' => $cash->id,
            'reference' => 'OR-1001',
        ])->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('settlement.payment_method.name', 'Online Transfer')
            ->assertJsonPath('settlement.financial_account.name', 'Operating Checking')
            ->assertJsonPath('settlement.ledger_effect', 'same_account');

        $this->assertDatabaseHas('cheque_settlements', ['cheque_id' => $cheque->id, 'financial_account_id' => $checking->id, 'ledger_effect' => 'same_account']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('journal_entries', 0);

        $this->postJson("/api/cheques/{$cheque->id}/void-settlement", [
            'reason' => 'Cheque was cleared against the wrong record',
        ])->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('payment_date', null)
            ->assertJsonPath('settlement.status', 'voided')
            ->assertJsonPath('settlement.void_reason', 'Cheque was cleared against the wrong record');

        $this->assertDatabaseHas('cheque_settlements', [
            'cheque_id' => $cheque->id,
            'status' => 'voided',
            'void_reason' => 'Cheque was cleared against the wrong record',
        ]);
        $this->getJson('/api/cheques?status=settled_history')
            ->assertOk()
            ->assertJsonPath('data.0.id', $cheque->id)
            ->assertJsonPath('data.0.settlement.status', 'voided');
        $this->getJson('/api/cheques?status=voided&payment_from=2026-11-02&payment_to=2026-11-02')
            ->assertOk()
            ->assertJsonPath('data.0.id', $cheque->id);

        $this->postJson("/api/cheques/{$cheque->id}/settle", [
            'settlement_date' => '2026-11-03',
            'reference' => 'OR-1001-CORRECTED',
        ])->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('settlement.status', 'posted');
        $this->assertDatabaseCount('cheque_settlements', 2);
    }

    public function test_cheque_cannot_be_settled_without_enough_available_balance(): void
    {
        $checking = $this->checkingAccount();
        $checking->forceFill(['current_balance' => 0, 'available_balance' => 0])->saveQuietly();
        $cheque = $this->cheque($checking, ['amount' => 5000]);
        PaymentMethod::create(['code' => 'ONLINE-NO-FUNDS', 'name' => 'Online Transfer', 'type' => 'bank_transfer', 'is_active' => true]);

        $this->postJson("/api/cheques/{$cheque->id}/settle", [
            'settlement_date' => '2026-11-02',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('financial_account_id')
            ->assertJsonPath('errors.financial_account_id.0', 'Deposit PHP 5000.0000 more before settling this cheque.');

        $this->assertDatabaseMissing('cheque_settlements', ['cheque_id' => $cheque->id]);
        $this->assertSame('pending', $cheque->fresh()->status);
    }

    public function test_overdue_cheque_settlement_can_include_a_linked_expense(): void
    {
        $checking = $this->checkingAccount();
        $checking->forceFill(['current_balance' => 125, 'available_balance' => 125])->saveQuietly();
        $cheque = $this->cheque($checking, [
            'cheque_number' => 'OVERDUE-WITH-PENALTY',
            'due_date' => '2026-11-01',
            'amount' => 100,
        ]);
        PaymentMethod::create(['code' => 'ONLINE-FEE', 'name' => 'Online Transfer', 'type' => 'bank_transfer', 'is_active' => true]);
        $penalty = ExpenseItem::query()->where('system_key', 'CHEQUE_PENALTY')->firstOrFail();

        $this->postJson("/api/cheques/{$cheque->id}/settle", [
            'settlement_date' => '2026-11-02',
            'reference' => 'CHK-PENALTY-25',
            'additional_expense_amount' => 25,
            'expense_item_id' => $penalty->id,
            'expense_reason' => 'Late clearing penalty',
        ])->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('settlement.amount', '125.0000')
            ->assertJsonPath('settlement.linked_expense.amount', '25.0000')
            ->assertJsonPath('settlement.linked_expense.expense_item.system_key', 'CHEQUE_PENALTY');

        $settlementId = $cheque->fresh()->settlement->id;
        $this->assertDatabaseHas('expenses', [
            'financial_account_id' => $checking->id,
            'cheque_id' => $cheque->id,
            'cheque_settlement_id' => $settlementId,
            'expense_item_id' => $penalty->id,
            'amount' => 25,
            'status' => 'paid',
            'source_type' => 'cheque_settlement',
            'source_id' => $settlementId,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'chart_account_id' => $penalty->chart_account_id,
            'debit' => 25,
            'credit' => 0,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'chart_account_id' => $checking->chart_account_id,
            'debit' => 0,
            'credit' => 25,
        ]);
        $this->getJson("/api/expenses/ledger?financial_account_id={$checking->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source_type', 'cheque_settlement')
            ->assertJsonPath('data.0.cheque.id', $cheque->id)
            ->assertJsonPath('data.0.cheque_settlement.id', $settlementId);

        $this->assertSame('100.0000', $checking->fresh()->current_balance);
        $this->postJson("/api/cheques/{$cheque->id}/void-settlement", [
            'reason' => 'Penalty amount was entered incorrectly',
        ])->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('settlement.status', 'voided')
            ->assertJsonPath('settlement.linked_expense.status', 'cancelled');
        $this->assertSame('125.0000', $checking->fresh()->current_balance);
        $this->assertDatabaseHas('expenses', [
            'cheque_settlement_id' => $settlementId,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'kind' => 'reversal',
            'id' => $cheque->fresh()->settlement->reversal_journal_entry_id,
        ]);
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

    private function fundingAccount(string $name, string $kind, float $balance = 1000): FinancialAccount
    {
        $ledger = ChartAccount::create([
            'code' => 'FUNDING-'.ChartAccount::count(),
            'name' => $name.' ledger',
            'type' => 'asset',
        ]);
        $account = FinancialAccount::create([
            'name' => $name, 'kind' => $kind, 'currency' => 'PHP',
            'chart_account_id' => $ledger->id, 'is_company_wide' => true,
            'usable_for_payments' => true,
        ]);
        $account->forceFill(['current_balance' => $balance, 'available_balance' => $balance])->saveQuietly();

        return $account->fresh();
    }
}

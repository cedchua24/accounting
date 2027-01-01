<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\PaymentMethod;
use App\Models\ShopBranchIntegration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_credit_allows_past_and_future_payment_dates(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $headers = $this->branch('COMMONWEALTH', 'bakingstore-branch-1', 5);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-01 16:30:00', 'UTC'));
        $order = [
            'external_customer_id' => 120, 'external_order_id' => 9001,
            'order_date' => '2027-01-02',
            'order_total' => 1920, 'amount' => 500, 'currency' => 'PHP',
            'idempotency_key' => (string) Str::uuid(),
        ];

        foreach (['2026-12-31', '2027-01-02', '2027-01-03'] as $date) {
            $this->postJson('/api/integrations/customer-order/credit', $order + ['payment_date' => $date], $headers)
                ->assertUnprocessable()->assertJsonValidationErrors('amount')->assertJsonMissingValidationErrors('payment_date');
        }
        $this->postJson('/api/integrations/customer-order/credit', $order + ['payment_date' => '2027-02-30'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
    }

    public function test_overpayment_funds_credit_for_the_same_customer_and_branch_without_a_second_cash_receipt(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $commonwealth = $this->branch('COMMONWEALTH', 'bakingstore-branch-1', 5);
        $caloocan = $this->branch('CALOOCAN', 'bakingstore-branch-2', 8);
        $cash = FinancialAccount::create([
            'name' => 'Store cash', 'kind' => 'cash', 'currency' => 'PHP',
            'chart_account_id' => ChartAccount::create(['code' => 'CREDIT-TEST-CASH', 'name' => 'Cash', 'type' => 'asset'])->id,
            'is_company_wide' => true, 'usable_for_receipts' => true,
        ]);
        $method = PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $date = today()->toDateString();
        $order = [
            'external_customer_id' => 120, 'external_order_id' => 9001,
            'order_date' => $date, 'payment_date' => $date,
            'order_total' => 4900, 'amount' => 6500, 'currency' => 'PHP',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $receipt = $this->postJson('/api/integrations/customer-order/payments', $order + [
            'source' => 'bakingstore-branch-1', 'external_branch_id' => 5,
            'branch_name' => 'Commonwealth', 'customer_name' => 'Credit Customer',
            'financial_account_id' => $cash->id, 'payment_method_id' => $method->id,
            'excess_allocations' => [['purpose' => 'customer_credit', 'amount' => 1600]],
        ], $commonwealth)->assertCreated()->assertJsonPath('order_payment', '4900.0000');
        $balance = '/api/integrations/customer-credit?external_customer_id=120&currency=PHP';
        $apply = '/api/integrations/customer-order/credit';
        $nextOrder = array_replace($order, [
            'external_order_id' => 9002, 'amount' => 1600, 'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->getJson($balance, $commonwealth)->assertOk()->assertJsonPath('available_credit', '1600.0000');
        $report = $this->getJson('/api/customer-credits?search=Credit%20Customer')->assertOk()
            ->assertJsonPath('totals.0.balance', '1600.0000')
            ->assertJsonPath('data.0.customer', 'Credit Customer')->assertJsonPath('data.0.branch', 'COMMONWEALTH')
            ->assertJsonPath('data.0.balance', '1600.0000')->json('data.0');
        $history = '/api/customer-credits/history?'.http_build_query([
            'customer_id' => $report['customer_id'], 'branch_id' => $report['branch_id'], 'currency' => 'PHP',
        ]);
        $branchHistory = '/api/integrations/customer-credits/history?'.http_build_query([
            'customer_id' => $report['customer_id'], 'currency' => 'PHP',
        ]);
        $this->getJson($branchHistory)->assertUnprocessable();
        $this->getJson($branchHistory.'&branch_id='.$report['branch_id'], $caloocan)
            ->assertOk()->assertJsonPath('balance', '0.0000')->assertJsonCount(0, 'data');
        $this->getJson($branchHistory, $commonwealth)->assertOk()->assertJsonPath('balance', '1600.0000')
            ->assertJsonPath('data.0.event', 'added')->assertJsonPath('data.0.payment_methods.0', 'Cash');
        $this->getJson($balance, $caloocan)->assertOk()->assertJsonPath('available_credit', '0.0000');
        $this->getJson('/api/integrations/customer-credits')->assertUnprocessable();
        $this->getJson('/api/integrations/customer-credits?branch_id='.$report['branch_id'], $caloocan)
            ->assertOk()->assertJsonPath('branch_name', 'CALOOCAN')->assertJsonCount(0, 'data');
        $this->getJson('/api/integrations/customer-credits', $commonwealth)
            ->assertOk()->assertJsonPath('branch_name', 'COMMONWEALTH')->assertJsonPath('data.0.balance', '1600.0000');
        $this->postJson($apply, $nextOrder, $caloocan)->assertUnprocessable();
        $this->postJson($apply, array_replace($nextOrder, ['external_customer_id' => 121]), $commonwealth)->assertUnprocessable();
        $this->postJson($apply, array_replace($nextOrder, ['amount' => 1601]), $commonwealth)->assertUnprocessable();

        $this->postJson($apply, $nextOrder, $commonwealth)->assertCreated()
            ->assertJsonPath('total_received', '0.0000')
            ->assertJsonPath('order_payment', '1600.0000')
            ->assertJsonPath('customer_credit_entries.0.amount', '1600.0000')
            ->assertJsonPath('balance', '3300.0000');
        $this->postJson($apply, $nextOrder, $commonwealth)->assertCreated()->assertJsonCount(1, 'customer_credit_entries');
        $this->getJson($balance, $commonwealth)->assertOk()->assertJsonPath('available_credit', '0.0000');
        $this->getJson('/api/integrations/customer-credits', $commonwealth)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_id', $report['customer_id'])
            ->assertJsonPath('data.0.balance', '0.0000')->assertJsonPath('totals.0.balance', '0.0000');
        $this->getJson($branchHistory, $commonwealth)->assertOk()->assertJsonPath('balance', '0.0000')
            ->assertJsonPath('data.0.event', 'applied')->assertJsonPath('data.0.balance', '0.0000')
            ->assertJsonPath('data.1.balance', '1600.0000');
        $this->getJson($history)->assertOk()->assertJsonPath('balance', '0.0000')
            ->assertJsonPath('data.0.event', 'applied')->assertJsonPath('data.0.payment_methods.0', 'Customer credit')
            ->assertJsonPath('data.0.amount', '-1600.0000')->assertJsonPath('data.0.balance', '0.0000')
            ->assertJsonPath('data.1.event', 'added')->assertJsonPath('data.1.payment_methods.0', 'Cash')
            ->assertJsonPath('data.1.balance', '1600.0000');
        $this->getJson($history.'&page=1&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('last_page', 2)->assertJsonPath('customer', 'Credit Customer')
            ->assertJsonPath('data.0.event', 'applied')->assertJsonPath('data.0.balance', '0.0000');
        $this->getJson($history.'&page=2&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('balance', '0.0000')->assertJsonPath('data.0.event', 'added')
            ->assertJsonPath('data.0.balance', '1600.0000');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('customer_credit_applications', 1);
        $this->assertSame('6500.0000', $cash->refresh()->current_balance);
        $this->postJson('/api/payments/'.$receipt->json('data.0.id').'/void', ['reason' => 'Test void'])->assertUnprocessable();

        $this->postJson('/api/integrations/customer-order/payments', array_replace($nextOrder, [
            'amount' => 3300, 'idempotency_key' => (string) Str::uuid(),
        ]) + [
            'source' => 'bakingstore-branch-1', 'external_branch_id' => 5,
            'branch_name' => 'Commonwealth', 'customer_name' => 'Credit Customer',
            'financial_account_id' => $cash->id, 'payment_method_id' => $method->id,
        ], $commonwealth)->assertCreated()
            ->assertJsonPath('invoice.status', 'paid')
            ->assertJsonPath('total_received', '3300.0000')
            ->assertJsonPath('balance', '0.0000');

        $unusedReceipt = $this->postJson('/api/integrations/customer-order/payments', array_replace($order, [
            'external_order_id' => 9003, 'idempotency_key' => (string) Str::uuid(),
        ]) + [
            'source' => 'bakingstore-branch-1', 'external_branch_id' => 5,
            'branch_name' => 'Commonwealth', 'customer_name' => 'Credit Customer',
            'financial_account_id' => $cash->id, 'payment_method_id' => $method->id,
            'excess_allocations' => [['purpose' => 'customer_credit', 'amount' => 1600]],
        ], $commonwealth)->assertCreated();
        $this->postJson('/api/payments/'.$unusedReceipt->json('data.0.id').'/void', ['reason' => 'Test unused credit void'])->assertOk();
        $this->getJson($history)->assertOk()->assertJsonPath('balance', '0.0000')->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.event', 'voided')->assertJsonPath('data.0.payment_methods.0', 'Cash');
        $this->getJson('/api/customer-credits')->assertOk()->assertJsonPath('totals.0.balance', '0.0000');

        $walletAccount = FinancialAccount::create([
            'name' => 'Store wallet', 'kind' => 'e_wallet', 'currency' => 'PHP',
            'chart_account_id' => ChartAccount::create(['code' => 'CREDIT-TEST-WALLET', 'name' => 'Wallet', 'type' => 'asset'])->id,
            'is_company_wide' => true, 'usable_for_receipts' => true,
        ]);
        $walletMethod = PaymentMethod::create(['code' => 'WALLET', 'name' => 'E-Wallet', 'type' => 'e_wallet']);

        foreach ([9004 => [$cash, $method], 9005 => [$walletAccount, $walletMethod]] as $orderId => [$account, $paymentMethod]) {
            $this->postJson('/api/integrations/customer-order/payments', array_replace($order, [
                'external_order_id' => $orderId, 'idempotency_key' => (string) Str::uuid(),
            ]) + [
                'source' => 'bakingstore-branch-1', 'external_branch_id' => 5,
                'branch_name' => 'Commonwealth', 'customer_name' => 'Credit Customer',
                'financial_account_id' => $account->id, 'payment_method_id' => $paymentMethod->id,
                'excess_allocations' => [['purpose' => 'customer_credit', 'amount' => 1600]],
            ], $commonwealth)->assertCreated();
        }
        $this->postJson($apply, array_replace($nextOrder, [
            'external_order_id' => 9006, 'amount' => 2000, 'idempotency_key' => (string) Str::uuid(),
        ]), $commonwealth)->assertCreated();

        $methods = '/api/customer-credits/payment-methods';
        $this->getJson($methods.'?branch_id='.$report['branch_id'])->assertOk()
            ->assertJsonPath('totals.0.available', '1200.0000')
            ->assertJsonPath('data.0.payment_method', 'E-Wallet')
            ->assertJsonPath('data.0.financial_account.id', $walletAccount->id)
            ->assertJsonPath('data.0.used', '400.0000')->assertJsonPath('data.0.available', '1200.0000')
            ->assertJsonPath('data.1.payment_method', 'Cash')
            ->assertJsonPath('data.1.financial_account.name', 'Store cash')
            ->assertJsonPath('data.1.funded', '3200.0000')->assertJsonPath('data.1.available', '0.0000');
        $this->getJson($methods.'?branch_id='.Branch::where('code', 'CALOOCAN')->value('id'))->assertOk()->assertJsonCount(0, 'data');

        $secondWallet = FinancialAccount::create([
            'name' => 'Second store wallet', 'kind' => 'e_wallet', 'currency' => 'PHP', 'account_number' => '12340567',
            'chart_account_id' => ChartAccount::create(['code' => 'CREDIT-TEST-WALLET-2', 'name' => 'Second wallet', 'type' => 'asset'])->id,
            'is_company_wide' => true, 'usable_for_receipts' => true,
        ]);
        $this->postJson('/api/integrations/customer-order/payments', array_replace($order, [
            'external_order_id' => 9007, 'idempotency_key' => (string) Str::uuid(),
        ]) + [
            'source' => 'bakingstore-branch-1', 'external_branch_id' => 5,
            'branch_name' => 'Commonwealth', 'customer_name' => 'Credit Customer',
            'financial_account_id' => $secondWallet->id, 'payment_method_id' => $walletMethod->id,
            'excess_allocations' => [['purpose' => 'customer_credit', 'amount' => 1600]],
        ], $commonwealth)->assertCreated();
        $this->getJson($methods)->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('totals.0.available', '2800.0000')
            ->assertJsonPath('data.0.payment_method', 'E-Wallet')
            ->assertJsonPath('data.0.financial_account.id', $secondWallet->id)
            ->assertJsonPath('data.0.financial_account.account_number_last4', '0567')
            ->assertJsonMissingPath('data.0.financial_account.account_number')
            ->assertJsonPath('data.0.available', '1600.0000')
            ->assertJsonPath('data.1.payment_method', 'E-Wallet')
            ->assertJsonPath('data.1.financial_account.id', $walletAccount->id)
            ->assertJsonPath('data.1.available', '1200.0000');
        $historyPath = $methods.'/history?'.http_build_query([
            'currency' => 'PHP', 'payment_method' => 'E-Wallet', 'account' => $secondWallet->id,
        ]);
        $this->getJson($historyPath)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('financial_account.id', $secondWallet->id)
            ->assertJsonPath('balance', '1600.0000')
            ->assertJsonPath('data.0.customer', 'Credit Customer')
            ->assertJsonPath('data.0.branch', 'COMMONWEALTH')
            ->assertJsonPath('data.0.amount', '1600.0000');
        $this->getJson($historyPath.'&branch_id='.Branch::where('code', 'CALOOCAN')->value('id'))
            ->assertOk()->assertJsonCount(0, 'data');
        $cashHistory = $methods.'/history?'.http_build_query([
            'currency' => 'PHP', 'payment_method' => 'Cash', 'account' => $cash->id,
        ]);
        $this->getJson($cashHistory)->assertOk()->assertJsonCount(6, 'data')
            ->assertJsonPath('balance', '0.0000')
            ->assertJsonFragment(['event' => 'voided', 'amount' => '-1600.0000']);
        $firstWalletHistory = $methods.'/history?'.http_build_query([
            'currency' => 'PHP', 'payment_method' => 'E-Wallet', 'account' => $walletAccount->id,
        ]);
        $this->getJson($firstWalletHistory)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('balance', '1200.0000')
            ->assertJsonPath('data.0.event', 'applied')->assertJsonPath('data.0.amount', '-400.0000')
            ->assertJsonPath('data.1.event', 'added')->assertJsonPath('data.1.amount', '1600.0000');
        $movements = '/api/customer-credits/movements';
        $this->getJson($movements)->assertOk()->assertJsonCount(8, 'data')
            ->assertJsonFragment(['event' => 'added', 'payment_method' => 'E-Wallet', 'amount' => '1600.0000'])
            ->assertJsonFragment(['event' => 'applied', 'payment_method' => 'Customer Credit', 'amount' => '-2000.0000'])
            ->assertJsonFragment(['event' => 'voided', 'payment_method' => 'Cash', 'amount' => '-1600.0000']);
        $this->getJson($movements.'?branch_id='.Branch::where('code', 'CALOOCAN')->value('id'))
            ->assertOk()->assertJsonCount(0, 'data');
    }

    private function branch(string $code, string $source, int $shopId): array
    {
        $branch = Branch::create([
            'code' => $code, 'name' => $code, 'is_active' => true,
            'inventory_account_id' => ChartAccount::create(['code' => $code.'-INV', 'name' => 'Inventory', 'type' => 'asset'])->id,
            'due_from_account_id' => ChartAccount::create(['code' => $code.'-DF', 'name' => 'Due from', 'type' => 'asset'])->id,
            'due_to_account_id' => ChartAccount::create(['code' => $code.'-DT', 'name' => 'Due to', 'type' => 'liability'])->id,
        ]);
        ShopBranchIntegration::create([
            'branch_id' => $branch->id, 'source_key' => $source, 'external_branch_id' => $shopId, 'is_active' => true,
        ]);

        return ['X-Accounting-Source' => $source, 'X-External-Branch-Id' => (string) $shopId];
    }
}

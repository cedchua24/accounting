<?php

namespace Tests\Feature;

use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountApplication;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegratedPurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_supplier_payment_is_upserted_and_posted_centrally(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $cashLedger = ChartAccount::create(['code' => '1002', 'name' => 'Supplier Cash', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Supplier Cash Account', 'kind' => 'cash', 'currency' => 'PHP',
            'chart_account_id' => $cashLedger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);
        $account->forceFill(['current_balance' => 5000])->save();
        $account->applications()->create([
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'source' => 'manual',
        ]);
        $method = PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $payload = [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2, 'branch_name' => 'Quezon City',
            'external_supplier_id' => 18, 'supplier_name' => 'AMAX',
            'external_order_id' => 2813, 'order_date' => '2026-10-10', 'order_total' => 3750,
            'financial_account_id' => $account->id, 'payment_method_id' => $method->id,
            'payment_date' => '2026-10-10', 'amount' => 1000, 'currency' => 'PHP',
            'installment_count' => 1, 'idempotency_key' => (string) Str::uuid(),
        ];

        $response = $this->postJson('/api/integrations/purchase-order/payments', $payload)
            ->assertCreated()
            ->assertJsonPath('total_payment', '1000.0000')
            ->assertJsonPath('balance', '2750.0000')
            ->assertJsonPath('purchase_order.legacy_id', 2813)
            ->assertJsonPath('data.0.status', 'posted');
        $paymentId = $response->json('data.0.id');

        $this->getJson('/api/integrations/purchase-order?source=bakingstore-branch-1&external_order_id=2813')
            ->assertOk()
            ->assertJsonPath('purchase_order.supplier.name', 'AMAX')
            ->assertJsonPath('balance', '2750.0000');
        $this->postJson('/api/integrations/purchase-orders/summaries', [
            'source' => 'bakingstore-branch-1',
            'external_order_ids' => [2813, 9999],
        ])->assertOk()
            ->assertJsonPath('data.2813.total_payment', '1000.0000')
            ->assertJsonPath('data.2813.balance', '2750.0000')
            ->assertJsonMissingPath('data.9999');
        $this->assertDatabaseHas('purchase_orders', [
            'legacy_source' => 'bakingstore-branch-1.order_supplier_transaction',
            'legacy_id' => 2813,
            'status' => 'partially_paid',
        ]);

        $this->postJson("/api/payments/{$paymentId}/void", ['reason' => 'Supplier payment correction'])
            ->assertOk();
        $this->getJson('/api/integrations/purchase-order?source=bakingstore-branch-1&external_order_id=2813')
            ->assertOk()
            ->assertJsonPath('total_payment', '0.0000')
            ->assertJsonPath('balance', '3750.0000');
    }

    public function test_assigned_credit_card_can_pay_a_purchase_order_without_the_cash_payment_flag(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $cardLedger = ChartAccount::create(['code' => '2102', 'name' => 'Supplier Card Payable', 'type' => 'liability']);
        $card = FinancialAccount::create([
            'name' => 'BDO AMEX',
            'kind' => 'credit_card',
            'currency' => 'PHP',
            'chart_account_id' => $cardLedger->id,
            'is_company_wide' => true,
            'credit_limit' => 400000,
            'statement_day' => 3,
            'due_day' => 26,
            'usable_for_receipts' => false,
            'usable_for_payments' => false,
        ]);
        $card->applications()->create([
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'source' => 'manual',
        ]);
        $method = PaymentMethod::create([
            'code' => 'CARD',
            'name' => 'Credit Card',
            'type' => 'credit_card',
            'creates_obligation' => true,
        ]);

        $this->postJson('/api/integrations/purchase-order/payments', [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2,
            'branch_name' => 'MDR Commonwealth',
            'external_supplier_id' => 18,
            'supplier_name' => 'AMAX',
            'external_order_id' => 3014,
            'order_date' => '2026-11-12',
            'order_total' => 44280.40,
            'financial_account_id' => $card->id,
            'payment_method_id' => $method->id,
            'payment_date' => '2026-11-12',
            'amount' => 44280.40,
            'currency' => 'PHP',
            'installment_count' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('total_payment', '44280.4000')
            ->assertJsonPath('balance', '0.0000')
            ->assertJsonPath('data.0.status', 'posted');

        $this->assertDatabaseHas('payment_obligations', [
            'type' => 'credit_card_statement',
            'financial_account_id' => $card->id,
            'principal_amount' => 44280.4000,
        ]);
        $this->assertSame('44280.4000', $card->fresh()->current_balance);
        $this->assertSame('355719.6000', $card->fresh()->available_balance);
    }

    public function test_cheque_payment_requires_a_due_date_and_does_not_require_an_available_balance(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $checkingLedger = ChartAccount::create(['code' => '1008', 'name' => 'Supplier Checking', 'type' => 'asset']);
        $checking = FinancialAccount::create([
            'name' => 'BDO Checking Account',
            'kind' => 'checking_account',
            'currency' => 'PHP',
            'chart_account_id' => $checkingLedger->id,
            'is_company_wide' => true,
            'usable_for_payments' => true,
        ]);
        $checking->forceFill(['current_balance' => 0])->save();
        $checking->applications()->create([
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'source' => 'manual',
        ]);
        $method = PaymentMethod::create([
            'code' => 'CHEQUE',
            'name' => 'Cheque',
            'type' => 'cheque',
        ]);
        $payload = [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2,
            'branch_name' => 'MDR Commonwealth',
            'external_supplier_id' => 18,
            'supplier_name' => 'AMAX',
            'external_order_id' => 3015,
            'order_date' => '2026-11-12',
            'order_total' => 10000,
            'financial_account_id' => $checking->id,
            'payment_method_id' => $method->id,
            'payment_date' => '2026-11-12',
            'amount' => 10000,
            'currency' => 'PHP',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->postJson('/api/integrations/purchase-order/payments', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cheque_due_date');

        $response = $this->postJson('/api/integrations/purchase-order/payments', [
            ...$payload,
            'cheque_due_date' => '2026-12-12',
        ])->assertCreated()
            ->assertJsonPath('total_payment', '10000.0000')
            ->assertJsonPath('balance', '0.0000');
        $paymentId = $response->json('data.0.id');

        $this->assertDatabaseHas('cheques', [
            'payment_id' => $paymentId,
            'cheque_number' => 'CHQ-3015',
            'financial_account_id' => $checking->id,
            'issue_date' => '2026-11-12 00:00:00',
            'due_date' => '2026-12-12 00:00:00',
            'amount' => 10000,
            'status' => 'pending',
        ]);

        $this->postJson("/api/payments/{$paymentId}/void", ['reason' => 'Supplier payment correction'])
            ->assertOk();
        $this->assertDatabaseHas('cheques', [
            'payment_id' => $paymentId,
            'status' => 'cancelled',
        ]);
    }

    public function test_supplier_payment_rejects_an_account_without_available_balance(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $cashLedger = ChartAccount::create(['code' => '1009', 'name' => 'Empty Supplier Cash', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Empty Cash Account',
            'kind' => 'cash',
            'currency' => 'PHP',
            'chart_account_id' => $cashLedger->id,
            'is_company_wide' => true,
            'usable_for_receipts' => true,
            'usable_for_payments' => true,
            'current_balance' => 0,
        ]);
        $account->applications()->create([
            'application' => FinancialAccountApplication::PURCHASE_ORDER_PAYMENT,
            'source' => 'manual',
        ]);
        $method = PaymentMethod::create(['code' => 'CASH-EMPTY', 'name' => 'Cash', 'type' => 'cash']);

        $this->postJson('/api/integrations/purchase-order/payments', [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2,
            'branch_name' => 'MDR Commonwealth',
            'external_supplier_id' => 18,
            'supplier_name' => 'AMAX',
            'external_order_id' => 3016,
            'order_date' => '2026-11-26',
            'order_total' => 1000,
            'financial_account_id' => $account->id,
            'payment_method_id' => $method->id,
            'payment_date' => '2026-11-26',
            'amount' => 1000,
            'currency' => 'PHP',
            'installment_count' => 1,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('financial_account_id');

        $this->assertDatabaseCount('payments', 0);
    }
}

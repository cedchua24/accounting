<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\Counterparty;
use App\Models\PurchaseOrder;
use App\Models\PaymentMethod;
use App\Models\PaymentObligation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CreditCardTransactionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_inserts_and_posts_a_credit_card_transaction(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, $expense, $card] = $this->cardSetup(10000);
        $method = PaymentMethod::create([
            'code' => 'CARD', 'name' => 'Credit Card', 'type' => 'credit_card',
        ]);

        $response = $this->postJson("/api/credit-cards/{$card->id}/transactions", [
            'transaction_date' => '2026-10-04',
            'amount' => 1200,
            'installment_count' => 2,
            'reference' => 'MERCHANT-1001',
            'memo' => 'Team travel',
            'idempotency_key' => '47d3aa60-6cad-4d12-a204-7166dc01492c',
        ])->assertCreated()
            ->assertJsonPath('status', 'posted')
            ->assertJsonPath('amount', '1200.0000')
            ->assertJsonPath('lines.0.financial_account_id', $card->id)
            ->assertJsonPath('lines.0.installment_count', 2)
            ->assertJsonPath('lines.0.obligation_charges.0.obligation.statement_date', '2026-10-17T00:00:00.000000Z')
            ->assertJsonPath('lines.0.obligation_charges.0.obligation.due_date', '2026-11-07T00:00:00.000000Z')
            ->assertJsonPath('lines.0.obligation_charges.1.obligation.statement_date', '2026-11-17T00:00:00.000000Z')
            ->assertJsonPath('lines.0.obligation_charges.1.obligation.due_date', '2026-12-07T00:00:00.000000Z');

        $this->assertDatabaseHas('payments', [
            'id' => $response->json('id'), 'branch_id' => null,
            'offset_account_id' => $expense->id, 'type' => 'chart_account',
            'direction' => 'outflow', 'status' => 'posted',
        ]);
        $this->assertDatabaseHas('payment_lines', [
            'payment_id' => $response->json('id'), 'payment_method_id' => $method->id,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'branch_id' => null, 'chart_account_id' => $expense->id, 'debit' => 1200, 'credit' => 0,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'chart_account_id' => $card->chart_account_id, 'debit' => 0, 'credit' => 1200,
        ]);
        $this->assertSame('1200.0000', $card->fresh()->current_balance);
        $this->assertSame('8800.0000', $card->fresh()->available_balance);
    }

    public function test_it_rejects_an_amount_above_available_credit(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, $expense, $card] = $this->cardSetup(500);
        $method = PaymentMethod::create([
            'code' => 'CARD2', 'name' => 'Credit Card 2', 'type' => 'credit_card',
        ]);

        $this->postJson("/api/credit-cards/{$card->id}/transactions", [
            'payment_date' => '2026-10-04',
            'amount' => 501,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_it_rejects_per_transaction_accounting_overrides(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, $expense, $card] = $this->cardSetup(5000);
        $method = PaymentMethod::create([
            'code' => 'CARD3', 'name' => 'Credit Card 3', 'type' => 'credit_card',
        ]);

        $this->postJson("/api/credit-cards/{$card->id}/transactions", [
            'branch_id' => $branch->id,
            'offset_account_id' => $expense->id,
            'payment_method_id' => $method->id,
            'counterparty_id' => 1,
            'payment_date' => '2026-11-02',
            'amount' => 100,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id', 'offset_account_id', 'payment_method_id', 'counterparty_id']);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_an_optional_due_date_overrides_the_automatically_calculated_installment_dates(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [, , $card] = $this->cardSetup(2000);
        PaymentMethod::create([
            'code' => 'CARD4', 'name' => 'Credit Card 4', 'type' => 'credit_card',
        ]);

        $this->postJson("/api/credit-cards/{$card->id}/transactions", [
            'payment_date' => '2026-10-04',
            'due_date' => '2026-11-15',
            'amount' => 600,
            'installment_count' => 2,
        ])->assertCreated()
            ->assertJsonPath('lines.0.obligation_charges.0.obligation.due_date', '2026-11-15T00:00:00.000000Z')
            ->assertJsonPath('lines.0.obligation_charges.1.obligation.due_date', '2026-12-15T00:00:00.000000Z');

        $obligation = PaymentObligation::query()
            ->where('financial_account_id', $card->id)
            ->whereDate('statement_date', '2026-10-17')
            ->firstOrFail();
        $this->assertSame('2026-11-15', $obligation->due_date->toDateString());
    }

    public function test_it_edits_only_dates_and_details_by_reversing_and_replacing_the_charge(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, , $card] = $this->cardSetup(10000);
        PaymentMethod::create([
            'code' => 'CARD-EDIT', 'name' => 'Credit Card', 'type' => 'credit_card',
        ]);

        $created = $this->postJson("/api/credit-cards/{$card->id}/transactions", [
            'payment_date' => '2026-10-04',
            'amount' => 1200,
            'installment_count' => 2,
            'reference' => 'OLD-REF',
            'memo' => 'Original amount',
        ])->assertCreated();
        $supplier = Counterparty::create([
            'type' => 'supplier', 'code' => 'SUP-EDIT', 'name' => 'Edit Supplier',
        ]);
        $purchaseOrder = PurchaseOrder::create([
            'branch_id' => $branch->id,
            'number' => 'PO-3107',
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-04',
            'currency' => 'PHP',
            'total_amount' => 1200,
        ]);
        \App\Models\Payment::findOrFail($created->json('id'))->update([
            'type' => 'purchase_order',
            'branch_id' => $branch->id,
            'purchase_order_id' => $purchaseOrder->id,
        ]);

        $updated = $this->putJson("/api/credit-cards/{$card->id}/transactions/{$created->json('id')}", [
            'payment_date' => '2026-10-06',
            'due_date' => '2026-11-20',
            'memo' => 'Corrected date and details',
        ])->assertOk()
            ->assertJsonPath('replaced_payment_id', $created->json('id'))
            ->assertJsonPath('payment_date', '2026-10-06T00:00:00.000000Z')
            ->assertJsonPath('amount', '1200.0000')
            ->assertJsonPath('type', 'purchase_order')
            ->assertJsonPath('memo', 'Corrected date and details')
            ->assertJsonPath('lines.0.reference', 'OLD-REF')
            ->assertJsonPath('lines.0.installment_count', 2);

        $this->assertDatabaseHas('payments', [
            'id' => $created->json('id'),
            'status' => 'voided',
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $updated->json('id'),
            'status' => 'posted',
            'amount' => 1200,
        ]);
        $this->assertSame('1200.0000', $card->fresh()->current_balance);
        $this->assertSame('8800.0000', $card->fresh()->available_balance);

        $this->getJson("/api/credit-cards/{$card->id}/transactions")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $updated->json('id'))
            ->assertJsonPath('0.amount', '1200.0000')
            ->assertJsonPath('0.due_date', '2026-11-20')
            ->assertJsonPath('0.purchase_order_number', 'PO-3107')
            ->assertJsonPath('0.branch_name', 'Main Branch');

        $this->getJson('/api/credit-cards?as_of=2026-10-06')
            ->assertOk()
            ->assertJsonPath('data.0.source_purchase_order_number', 'PO-3107')
            ->assertJsonPath('data.0.source_branch_name', 'Main Branch');

        $this->putJson("/api/credit-cards/{$card->id}/transactions/{$updated->json('id')}", [
            'payment_date' => '2026-10-07',
            'amount' => 800,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    private function cardSetup(float $limit): array
    {
        $suffix = (string) (int) $limit;
        $inventory = ChartAccount::create(['code' => "INV-{$suffix}", 'name' => 'Inventory', 'type' => 'asset']);
        $dueFrom = ChartAccount::create(['code' => "DF-{$suffix}", 'name' => 'Due From', 'type' => 'asset']);
        $dueTo = ChartAccount::create(['code' => "DT-{$suffix}", 'name' => 'Due To', 'type' => 'liability']);
        $expense = ChartAccount::create(['code' => "EXP-{$suffix}", 'name' => 'Travel Expense', 'type' => 'expense']);
        $cardLedger = ChartAccount::create(['code' => "CARD-{$suffix}", 'name' => 'Card Payable', 'type' => 'liability']);
        $branch = Branch::create([
            'code' => "B-{$suffix}", 'name' => 'Main Branch', 'inventory_account_id' => $inventory->id,
            'due_from_account_id' => $dueFrom->id, 'due_to_account_id' => $dueTo->id,
        ]);
        $card = FinancialAccount::create([
            'name' => 'Corporate Card', 'kind' => 'credit_card', 'currency' => 'PHP',
            'chart_account_id' => $cardLedger->id, 'default_debit_account_id' => $expense->id,
            'is_company_wide' => true,
            'credit_limit' => $limit,
            'statement_day' => 17, 'due_day' => 7,
        ]);

        return [$branch, $expense, $card];
    }
}

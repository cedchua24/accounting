<?php

namespace Tests\Feature;

use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UnidentifiedReceiptApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unidentified_receipt_increases_real_account_and_matching_reverses_it(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $ledger = ChartAccount::create(['code' => 'GCASH-TEST', 'name' => 'GCash Test', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Owner GCash', 'kind' => 'e_wallet', 'currency' => 'PHP',
            'chart_account_id' => $ledger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);

        $created = $this->postJson('/api/unidentified-receipts', [
            'financial_account_id' => $account->id,
            'payment_type' => 'e_wallet',
            'receipt_date' => '2026-12-18',
            'amount' => 100,
            'sender_name' => 'Unknown private sender',
            'external_reference' => 'GCASH-ABC123',
        ])->assertCreated()
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('amount', '100.0000');

        $receiptId = $created->json('id');
        $this->assertSame("UR-{$receiptId}-20261218", $created->json('record_code'));
        $this->assertDatabaseHas('journal_lines', ['chart_account_id' => $ledger->id, 'debit' => 100, 'credit' => 0]);
        $this->assertSame('100.0000', $account->fresh()->current_balance);

        $this->getJson('/api/unidentified-receipts?status=open')
            ->assertOk()
            ->assertJsonPath('summary.open_amount', '100.0000')
            ->assertJsonPath('summary.open_count', 1)
            ->assertJsonPath('records.data.0.id', $receiptId);

        $this->postJson("/api/unidentified-receipts/{$receiptId}/resolve", [
            'resolution_type' => 'customer_payment',
            'resolution_date' => '2026-12-18',
            'resolution_reference' => 'CO-10-83415-20261218-B1',
            'resolution_reason' => 'Found and posted as the customer payment.',
        ])->assertOk()
            ->assertJsonPath('status', 'matched')
            ->assertJsonPath('resolution_type', 'customer_payment');

        $this->assertSame('0.0000', $account->fresh()->current_balance);
        $this->assertDatabaseHas('journal_entries', [
            'unidentified_receipt_id' => $receiptId,
            'kind' => 'account_balance_adjustment_reversal',
        ]);
    }

    public function test_personal_resolution_retains_money_and_reclassifies_the_liability(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $ledger = ChartAccount::create(['code' => 'PERSONAL-GCASH', 'name' => 'Personal GCash Test', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Owner Wallet', 'kind' => 'e_wallet', 'currency' => 'PHP',
            'chart_account_id' => $ledger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);

        $receiptId = $this->postJson('/api/unidentified-receipts', [
            'financial_account_id' => $account->id,
            'payment_type' => 'e_wallet',
            'receipt_date' => '2026-12-18',
            'amount' => 250,
            'sender_name' => 'Owner private transfer',
        ])->assertCreated()->json('id');

        $this->postJson("/api/unidentified-receipts/{$receiptId}/resolve", [
            'resolution_type' => 'personal',
            'resolution_date' => '2026-12-18',
            'resolution_reason' => 'Confirmed as owner personal money.',
        ])->assertOk()
            ->assertJsonPath('status', 'personal')
            ->assertJsonPath('resolution_type', 'personal');

        $this->assertSame('250.0000', $account->fresh()->current_balance);
        $personalAccountId = ChartAccount::where('code', 'OWNER_PERSONAL_FUNDS')->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'chart_account_id' => $personalAccountId,
            'debit' => 0,
            'credit' => 250,
        ]);
        $this->getJson('/api/unidentified-receipts?status=personal')
            ->assertOk()
            ->assertJsonPath('summary.personal_amount', '250.0000')
            ->assertJsonPath('records.data.0.id', $receiptId);
    }

    public function test_unidentified_deduction_decreases_account_and_can_be_retained_as_personal(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $ledger = ChartAccount::create(['code' => 'CASH-DEDUCTION', 'name' => 'Cash Deduction Test', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Store Cash', 'kind' => 'cash', 'currency' => 'PHP',
            'chart_account_id' => $ledger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);

        $created = $this->postJson('/api/unidentified-receipts', [
            'financial_account_id' => $account->id,
            'payment_type' => 'cash',
            'receipt_date' => '2026-12-19',
            'amount' => -1000,
            'sender_name' => 'Unknown deduction',
        ])->assertCreated()
            ->assertJsonPath('amount', '-1000.0000');

        $receiptId = $created->json('id');
        $this->assertSame("UD-{$receiptId}-20261219", $created->json('record_code'));
        $this->assertSame('-1000.0000', $account->fresh()->current_balance);
        $deductionAccountId = ChartAccount::where('code', 'UNIDENTIFIED_DEDUCTIONS')->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'chart_account_id' => $deductionAccountId,
            'debit' => 1000,
            'credit' => 0,
        ]);

        $this->getJson('/api/unidentified-receipts?status=open')
            ->assertOk()
            ->assertJsonPath('summary.open_deducted', '1000.0000');

        $this->postJson("/api/unidentified-receipts/{$receiptId}/resolve", [
            'resolution_type' => 'personal',
            'resolution_date' => '2026-12-19',
            'resolution_reason' => 'Confirmed as an owner personal deduction.',
        ])->assertOk()->assertJsonPath('status', 'personal');

        $this->assertSame('-1000.0000', $account->fresh()->current_balance);
        $personalAccountId = ChartAccount::where('code', 'OWNER_PERSONAL_FUNDS')->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'chart_account_id' => $personalAccountId,
            'debit' => 1000,
            'credit' => 0,
        ]);
    }
}

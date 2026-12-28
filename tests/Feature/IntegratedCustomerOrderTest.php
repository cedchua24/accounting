<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountApplication;
use App\Models\PaymentMethod;
use App\Models\ShopBranchIntegration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegratedCustomerOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_refund_list_reads_online_orders_and_only_returns_account_overpayments(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $cashLedger = ChartAccount::create(['code' => '1001', 'name' => 'Central Cash', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Cash Store', 'kind' => 'cash', 'currency' => 'PHP',
            'chart_account_id' => $cashLedger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);
        $account->applications()->create([
            'application' => FinancialAccountApplication::CUSTOMER_RECEIPT,
            'source' => 'manual',
        ]);
        $account->applications()->create([
            'application' => FinancialAccountApplication::CUSTOMER_REFUND,
            'source' => 'manual',
        ]);
        $method = PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);

        $paymentResponse = $this->postJson('/api/integrations/customer-order/payments', [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2, 'branch_name' => 'Quezon City',
            'external_customer_id' => 15, 'customer_name' => 'Juan Customer',
            'external_order_id' => 900, 'order_date' => '2026-10-04', 'order_total' => 950,
            'financial_account_id' => $account->id, 'payment_method_id' => $method->id,
            'payment_date' => '2026-10-04', 'amount' => 500, 'currency' => 'PHP',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();

        $transactionBranchId = $paymentResponse->json('invoice.branch_id');
        $integrationBranch = Branch::create([
            'code' => 'QC-INTEGRATION',
            'name' => 'Quezon City Integration',
            'inventory_account_id' => ChartAccount::create(['code' => 'QC-INV', 'name' => 'QC Inventory', 'type' => 'asset'])->id,
            'due_from_account_id' => ChartAccount::create(['code' => 'QC-DF', 'name' => 'QC Due From', 'type' => 'asset'])->id,
            'due_to_account_id' => ChartAccount::create(['code' => 'QC-DT', 'name' => 'QC Due To', 'type' => 'liability'])->id,
            'is_active' => true,
        ]);
        $integrationBranchId = $integrationBranch->id;
        ShopBranchIntegration::create([
            'branch_id' => $integrationBranchId,
            'source_key' => 'bakingstore-branch-1',
            'display_name' => 'Quezon City',
            'external_branch_id' => 2,
            'api_base_url' => 'http://commonwealth.test/api',
            'is_active' => true,
        ]);
        config(['services.bakingstore.integration_key' => 'shared-refund-key']);
        Http::fake([
            'http://commonwealth.test/api/integrations/accounting/customer-order-refund-candidates' => Http::response([
                'data' => [[
                    'external_order_id' => 900,
                    'order_date' => '2026-10-04',
                    'order_total' => '400.0000',
                ]],
                'total_count' => 1,
            ]),
        ]);

        $this->postJson('/api/shopOrderTransaction/fetchOnlineShopOrderRefundTransactionListV2', [
                'branch_id' => $integrationBranchId,
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-31',
            ])->assertOk()
                ->assertJsonPath('total_count', 1)
                ->assertJsonPath('data.0.transaction_id', 900)
                ->assertJsonPath('data.0.total_amount', '400.0000')
                ->assertJsonPath('data.0.total_account', '500.0000')
                ->assertJsonPath('data.0.refund_amount', '100.0000')
                ->assertJsonPath('data.0.branch_id', $transactionBranchId)
                ->assertJsonPath('data.0.customer_name', 'Juan Customer')
                ->assertJsonPath('data.0.payment_method_name', 'Cash')
                ->assertJsonPath('data.0.financial_account_name', 'Cash Store');

        $refund = $this->postJson('/api/customer-refunds', [
                'branch_id' => $integrationBranchId,
                'transaction_id' => 900,
                'financial_account_id' => $account->id,
                'payment_method_id' => $method->id,
                'recipient_name' => 'Juan Customer',
                'reference' => 'CASH-REFUND-900',
            ])->assertCreated()
                ->assertJsonPath('status', 'posted')
                ->assertJsonPath('amount', '100.0000')
                ->assertJsonPath('recipient_name', 'Juan Customer')
                ->assertJsonPath('original_payment_id', $paymentResponse->json('data.0.id'));

        $this->assertDatabaseHas('customer_refunds', [
                'id' => $refund->json('id'),
                'branch_id' => $transactionBranchId,
                'amount' => 100,
                'recipient_name' => 'Juan Customer',
                'reference' => 'CASH-REFUND-900',
                'status' => 'posted',
            ]);
        $this->postJson('/api/customer-refunds', [
                'branch_id' => $integrationBranchId,
                'transaction_id' => 900,
                'financial_account_id' => $account->id,
                'payment_method_id' => $method->id,
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('transaction_id');

        Http::assertSent(function ($request) {
            $payload = $request->data();

            return $request->url()
                === 'http://commonwealth.test/api/integrations/accounting/customer-order-refund-candidates'
                && $request->hasHeader('X-Accounting-Integration-Key', 'shared-refund-key')
                && (($payload['transaction_id'] ?? null) === 900
                    || ($payload['transaction_ids'] ?? null) === [900]);
        });
    }

    public function test_configured_caloocan_branch_is_used_even_when_order_has_another_shop_id(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $branch = Branch::create([
            'code' => 'MDR-CALOOCAN',
            'name' => 'MDR-CALOOCAN',
            'inventory_account_id' => ChartAccount::create(['code' => 'CAL-INV', 'name' => 'Inventory', 'type' => 'asset'])->id,
            'due_from_account_id' => ChartAccount::create(['code' => 'CAL-DF', 'name' => 'Due From', 'type' => 'asset'])->id,
            'due_to_account_id' => ChartAccount::create(['code' => 'CAL-DT', 'name' => 'Due To', 'type' => 'liability'])->id,
            'is_active' => true,
        ]);
        ShopBranchIntegration::create([
            'branch_id' => $branch->id,
            'source_key' => 'bakingstore-branch-2',
            'external_branch_id' => 8,
            'is_active' => true,
        ]);
        $account = FinancialAccount::create([
            'chart_account_id' => ChartAccount::create(['code' => 'CAL-CASH', 'name' => 'Cash', 'type' => 'asset'])->id,
            'name' => 'Store Cash', 'kind' => 'cash', 'currency' => 'PHP',
            'is_company_wide' => true, 'usable_for_receipts' => true,
        ]);
        $method = PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $payload = [
            'source' => 'bakingstore-branch-2',
            'external_branch_id' => 5, 'branch_name' => 'MDR CALOOCAN',
            'external_customer_id' => 15, 'customer_name' => 'Store Customer',
            'external_order_id' => 900, 'order_date' => '2026-12-28', 'order_total' => 500,
            'financial_account_id' => $account->id, 'payment_method_id' => $method->id,
            'payment_date' => '2026-12-28', 'amount' => 500, 'currency' => 'PHP',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $url = '/api/integrations/customer-order/payments';

        $this->postJson($url, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('external_branch');
        $this->assertDatabaseCount('branches', 1);
        $this->assertDatabaseCount('payments', 0);

        $headers = ['X-Accounting-Source' => 'bakingstore-branch-2', 'X-External-Branch-Id' => '8'];
        $this->postJson($url, array_replace($payload, ['source' => 'bakingstore-branch-1']), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source');

        $this->postJson($url, $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('invoice.branch_id', $branch->id)
            ->assertJsonPath('data.0.branch_id', $branch->id)
            ->assertJsonPath('data.0.status', 'posted');
        $this->assertDatabaseCount('branches', 1);
        $this->assertDatabaseHas('branches', ['id' => $branch->id, 'name' => 'MDR-CALOOCAN', 'legacy_id' => null]);
    }

    public function test_branch_shop_order_payment_is_upserted_and_posted_centrally(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $cashLedger = ChartAccount::create(['code' => '1001', 'name' => 'Central Cash', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Cash Store', 'kind' => 'cash', 'currency' => 'PHP',
            'chart_account_id' => $cashLedger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);
        $account->applications()->create([
            'application' => FinancialAccountApplication::CUSTOMER_RECEIPT,
            'source' => 'manual',
        ]);
        $method = PaymentMethod::create(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash']);
        $key = (string) Str::uuid();
        $payload = [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2, 'branch_name' => 'Quezon City',
            'external_customer_id' => 15, 'customer_name' => 'Juan Customer',
            'external_order_id' => 900, 'order_date' => '2026-10-04', 'order_total' => 950,
            'financial_account_id' => $account->id, 'payment_method_id' => $method->id,
            'payment_date' => '2026-10-04', 'amount' => 500, 'currency' => 'PHP',
            'reference' => 'OR-900', 'idempotency_key' => $key,
        ];

        $response = $this->postJson('/api/integrations/customer-order/payments', $payload)
            ->assertCreated()
            ->assertJsonPath('total_payment', '500.0000')
            ->assertJsonPath('balance', '450.0000')
            ->assertJsonPath('data.0.status', 'posted');
        $paymentId = $response->json('data.0.id');

        $this->postJson('/api/integrations/customer-order/payments', $payload)
            ->assertCreated()->assertJsonCount(1, 'data');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('branches', ['legacy_source' => 'bakingstore-branch-1.shop', 'legacy_id' => 2]);
        $this->assertDatabaseHas('counterparties', ['legacy_source' => 'bakingstore-branch-1.customer', 'legacy_id' => 15]);

        $this->getJson('/api/integrations/customer-order?source=bakingstore-branch-1&external_order_id=900')
            ->assertOk()->assertJsonPath('balance', '450.0000');
        $this->postJson('/api/integrations/customer-orders/summaries', [
            'source' => 'bakingstore-branch-1',
            'external_order_ids' => [900, 901],
        ])->assertOk()
            ->assertJsonPath('data.900.total_payment', '500.0000')
            ->assertJsonPath('data.900.invoice.legacy_id', 900)
            ->assertJsonMissingPath('data.901');

        $refundCandidatePayload = [
            'source' => 'bakingstore-branch-1',
            'orders' => [
                ['external_order_id' => 900, 'order_date' => '2026-10-04', 'order_total' => 400],
                ['external_order_id' => 901, 'order_date' => '2026-10-04', 'order_total' => 100],
            ],
        ];

        $this->postJson('/api/integrations/customer-orders/refund-candidates', $refundCandidatePayload)
            ->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('total_count', 1)
            ->assertJsonPath('data.0.transaction_id', 900)
            ->assertJsonPath('data.0.date', '2026-10-04')
            ->assertJsonPath('data.0.total_amount', '400.0000')
            ->assertJsonPath('data.0.total_account', '500.0000')
            ->assertJsonPath('data.0.refund_amount', '100.0000')
            ->assertJsonPath('data.0.total_refunded', '0.0000')
            ->assertJsonPath('data.0.customer_name', 'Juan Customer')
            ->assertJsonPath('data.0.payment_method_name', 'Cash')
            ->assertJsonPath('data.0.financial_account_name', 'Cash Store')
            ->assertJsonPath('data.0.original_payment_id', $paymentId);

        $this->postJson('/api/shopOrderTransaction/fetchOnlineShopOrderRefundTransactionListV2', $refundCandidatePayload)
            ->assertOk()
            ->assertJsonPath('total_count', 1)
            ->assertJsonPath('data.0.transaction_id', 900)
            ->assertJsonPath('data.0.refund_amount', '100.0000');

        $this->postJson('/api/shopOrderTransaction/fetchOnlineShopOrderRefundTransactionListV2', [
            'source' => 'bakingstore-branch-1',
            'orders' => [
                ['external_order_id' => 900, 'order_date' => '2026-10-04', 'order_total' => 500],
            ],
        ])->assertOk()
            ->assertJsonPath('total_count', 0)
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/integrations/customer-payment-report?source=bakingstore-branch-1&date_from=2026-10-01&date_to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('total_cash', '500.0000')
            ->assertJsonPath('total_online', '0.0000')
            ->assertJsonPath('total_sales', '500.0000')
            ->assertJsonPath('data.0.date', '2026-10-04')
            ->assertJsonPath('data.0.total_count', 1)
            ->assertJsonPath('data.0.customers.0.external_customer_id', 15)
            ->assertJsonPath('data.0.customers.0.total_sales', '500.0000')
            ->assertJsonPath('data.0.orders.0.external_order_id', 900)
            ->assertJsonPath('data.0.orders.0.total_sales', '500.0000')
            ->assertJsonPath('data.0.accounts.0.account_name', 'Cash Store');

        $reconciliation = $this->getJson('/api/integrations/customer-payment-reconciliation?source=bakingstore-branch-1&financial_account_id='.$account->id.'&order_date=2026-10-04')
            ->assertOk()
            ->assertJsonPath('total_count', 1)
            ->assertJsonPath('confirmed_count', 0)
            ->assertJsonPath('data.0.external_order_id', 900);
        $lineId = $reconciliation->json('data.0.id');

        $this->putJson("/api/integrations/customer-payment-lines/{$lineId}/confirmation", ['confirmed' => true])
            ->assertOk()
            ->assertJsonPath('confirmed_by.id', auth()->id());
        $this->assertDatabaseMissing('payment_lines', ['id' => $lineId, 'confirmed_at' => null]);

        $this->getJson('/api/integrations/customer-payment-reconciliation?source=bakingstore-branch-1&financial_account_id='.$account->id.'&order_date=2026-10-04')
            ->assertOk()
            ->assertJsonPath('confirmed_count', 1)
            ->assertJsonPath('confirmed_amount', '500.0000');
        $this->postJson("/api/payments/{$paymentId}/void", ['reason' => 'Cash entry correction'])
            ->assertOk();
        $this->getJson('/api/integrations/customer-order?source=bakingstore-branch-1&external_order_id=900')
            ->assertOk()->assertJsonPath('total_payment', '0.0000')->assertJsonPath('balance', '950.0000');
    }

    public function test_customer_payment_can_allocate_amount_above_order_total_to_lalamove_payable(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $gCashLedger = ChartAccount::create(['code' => '1001', 'name' => 'GCash Funds', 'type' => 'asset']);
        $gCashAccount = FinancialAccount::create([
            'name' => 'GCash Commonwealth', 'kind' => 'e_wallet', 'currency' => 'PHP',
            'chart_account_id' => $gCashLedger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);
        $gCashAccount->applications()->create([
            'application' => FinancialAccountApplication::CUSTOMER_RECEIPT,
            'source' => 'manual',
        ]);
        $gCashMethod = PaymentMethod::create(['code' => 'GCASH', 'name' => 'GCash', 'type' => 'e_wallet']);
        $bdoLedger = ChartAccount::create(['code' => '1002', 'name' => 'BDO Bank', 'type' => 'asset']);
        $bdoAccount = FinancialAccount::create([
            'name' => 'BDO Business Account', 'kind' => 'bank_account', 'currency' => 'PHP',
            'chart_account_id' => $bdoLedger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
        ]);
        $bdoAccount->applications()->create([
            'application' => FinancialAccountApplication::DELIVERY_PROVIDER_PAYMENT,
            'source' => 'manual',
        ]);
        $bankMethod = PaymentMethod::create(['code' => 'BANK', 'name' => 'Bank transfer', 'type' => 'bank_transfer']);
        $chequeMethod = PaymentMethod::create([
            'code' => 'CHEQUE',
            'name' => 'Cheque',
            'type' => 'cheque',
            'creates_obligation' => true,
        ]);

        $response = $this->postJson('/api/integrations/customer-order/payments', [
            'source' => 'bakingstore-branch-1',
            'external_branch_id' => 2, 'branch_name' => 'MDR COMMONWEALTH',
            'external_customer_id' => 15, 'customer_name' => 'Juan Customer',
            'external_order_id' => 901, 'order_date' => '2026-11-30', 'order_total' => 2540,
            'financial_account_id' => $gCashAccount->id, 'payment_method_id' => $gCashMethod->id,
            'payment_date' => '2026-11-30', 'amount' => 3000, 'currency' => 'PHP',
            'idempotency_key' => (string) Str::uuid(),
            'excess_allocations' => [[
                'purpose' => 'delivery_fee',
                'provider_name' => 'LALAMOVE',
                'amount' => 460,
                'notes' => 'Delivery fee collected from customer',
            ]],
        ])->assertCreated()
            ->assertJsonPath('total_received', '3000.0000')
            ->assertJsonPath('order_payment', '2540.0000')
            ->assertJsonPath('excess_allocated', '460.0000')
            ->assertJsonPath('balance', '0.0000')
            ->assertJsonPath('data.0.excess_allocations.0.purpose', 'delivery_fee')
            ->assertJsonPath('data.0.excess_allocations.0.provider_name', 'LALAMOVE');

        $paymentId = $response->json('data.0.id');
        $this->assertDatabaseHas('customer_payment_excess_allocations', [
            'payment_id' => $paymentId,
            'purpose' => 'delivery_fee',
            'provider_name' => 'LALAMOVE',
            'amount' => 460,
            'status' => 'held',
        ]);
        $this->assertDatabaseHas('chart_accounts', [
            'code' => 'DELIVERY-FEES-PAYABLE',
            'type' => 'liability',
        ]);

        $journalEntryId = DB::table('journal_entries')->where('payment_id', $paymentId)->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $journalEntryId,
            'chart_account_id' => $gCashLedger->id,
            'debit' => 3000,
            'credit' => 0,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $journalEntryId,
            'chart_account_id' => ChartAccount::where('code', 'AR-TRADE')->value('id'),
            'debit' => 0,
            'credit' => 2540,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $journalEntryId,
            'chart_account_id' => ChartAccount::where('code', 'DELIVERY-FEES-PAYABLE')->value('id'),
            'debit' => 0,
            'credit' => 460,
        ]);

        $this->postJson('/api/integrations/customer-orders/refund-candidates', [
            'source' => 'bakingstore-branch-1',
            'orders' => [[
                'external_order_id' => 901,
                'order_date' => '2026-11-30',
                'order_total' => 2540,
            ]],
        ])->assertOk()
            ->assertJsonPath('total_count', 0)
            ->assertJsonCount(0, 'data');

        $branchId = $response->json('invoice.branch_id');
        ShopBranchIntegration::create([
            'branch_id' => $branchId,
            'source_key' => 'bakingstore-branch-1',
            'display_name' => 'MDR Commonwealth',
            'external_branch_id' => 2,
            'api_base_url' => 'http://commonwealth.test/api',
            'is_active' => true,
        ]);
        config(['services.bakingstore.integration_key' => 'shared-refund-key']);
        Http::fake([
            'http://commonwealth.test/api/integrations/accounting/customer-order-refund-candidates' => Http::response([
                'data' => [[
                    'external_order_id' => 901,
                    'order_date' => '2026-11-30',
                    'order_total' => '2540.0000',
                ]],
            ]),
        ]);

        $this->postJson('/api/customer-refunds', [
            'branch_id' => $branchId,
            'transaction_id' => 901,
            'financial_account_id' => $gCashAccount->id,
            'payment_method_id' => $gCashMethod->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('transaction_id');

        $allocationId = DB::table('customer_payment_excess_allocations')
            ->where('payment_id', $paymentId)
            ->value('id');
        $this->getJson("/api/customer-payment-excess-allocations/{$allocationId}/settlement-options")
            ->assertOk()
            ->assertJsonPath('payment_methods.0.id', $bankMethod->id)
            ->assertJsonPath('financial_accounts.0.id', $bdoAccount->id)
            ->assertJsonCount(2, 'payment_methods')
            ->assertJsonMissing(['id' => $chequeMethod->id, 'type' => 'cheque'])
            ->assertJsonCount(1, 'financial_accounts');
        $this->postJson("/api/customer-payment-excess-allocations/{$allocationId}/settlements", [
            'financial_account_id' => $bdoAccount->id,
            'payment_method_id' => $bankMethod->id,
            'amount' => 460,
            'payment_date' => '2026-11-30',
            'reference' => 'BDO-LALAMOVE-901',
            'recipient_name' => 'LALAMOVE',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('destination_account_identifier');
        $settlement = $this->postJson("/api/customer-payment-excess-allocations/{$allocationId}/settlements", [
            'financial_account_id' => $bdoAccount->id,
            'payment_method_id' => $bankMethod->id,
            'amount' => 460,
            'transaction_fee' => 10,
            'payment_date' => '2026-11-30',
            'reference' => 'BDO-LALAMOVE-901',
            'notes' => 'Paid delivery rider',
            'recipient_name' => 'LALAMOVE',
            'destination_institution' => 'GCash',
            'destination_account_name' => 'Lalamove Philippines',
            'destination_account_identifier' => '09171234567',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('amount', '460.0000')
            ->assertJsonPath('transaction_fee', '10.0000')
            ->assertJsonPath('payout_method', 'bank_transfer')
            ->assertJsonPath('recipient_name', 'LALAMOVE')
            ->assertJsonPath('destination_institution', 'GCash')
            ->assertJsonPath('destination_account_name', 'Lalamove Philippines')
            ->assertJsonPath('masked_destination_account', '•••• 4567')
            ->assertJsonMissingPath('destination_account_identifier')
            ->assertJsonPath('payment.direction', 'outflow')
            ->assertJsonPath('payment.lines.0.financial_account.name', 'BDO Business Account')
            ->assertJsonPath('fee_expense.amount', '10.0000')
            ->assertJsonPath('fee_expense.status', 'paid')
            ->assertJsonPath('fee_payment.amount', '10.0000')
            ->assertJsonPath('fee_payment.status', 'posted')
            ->assertJsonPath('payment.lines.0.payment_method.name', 'Bank transfer');

        $settlementPaymentId = $settlement->json('payment_id');
        $this->assertDatabaseHas('customer_payment_excess_allocations', [
            'id' => $allocationId,
            'settled_amount' => 460,
            'status' => 'settled',
        ]);
        $this->assertDatabaseHas('customer_payment_excess_settlements', [
            'customer_payment_excess_allocation_id' => $allocationId,
            'payment_id' => $settlementPaymentId,
            'amount' => 460,
            'payout_method' => 'bank_transfer',
            'recipient_name' => 'LALAMOVE',
            'destination_account_identifier_last4' => '4567',
        ]);
        $this->assertNotSame(
            '09171234567',
            DB::table('customer_payment_excess_settlements')
                ->where('payment_id', $settlementPaymentId)
                ->value('destination_account_identifier'),
        );
        $settlementJournalId = DB::table('journal_entries')->where('payment_id', $settlementPaymentId)->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $settlementJournalId,
            'chart_account_id' => ChartAccount::where('code', 'DELIVERY-FEES-PAYABLE')->value('id'),
            'debit' => 460,
            'credit' => 0,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $settlementJournalId,
            'chart_account_id' => $bdoLedger->id,
            'debit' => 0,
            'credit' => 460,
        ]);

        $this->postJson("/api/payments/{$settlementPaymentId}/void", [
            'reason' => 'Wrong BDO payout reference',
        ])->assertOk();
        $this->assertDatabaseHas('customer_payment_excess_allocations', [
            'id' => $allocationId,
            'settled_amount' => 0,
            'status' => 'held',
        ]);
    }
}

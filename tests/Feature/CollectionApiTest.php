<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\Counterparty;
use App\Models\FinancialAccount;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\SalesInvoice;
use App\Models\ShopBranchIntegration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollectionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfirmed_report_only_returns_unconfirmed_posted_lines_for_the_mapped_branch(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, $offset, $wallet, $method, $customer, $invoice] = $this->references();
        $otherBranch = $branch->replicate()->fill(['code' => 'CALOOCAN', 'name' => 'Caloocan']);
        $otherBranch->save();
        $lineData = ['financial_account_id' => $wallet->id, 'payment_method_id' => $method->id, 'amount' => 100];

        $payment = $this->payment($branch, $offset, $customer, $invoice, 'PAY-TEST', '2026-11-11', 200);
        $pending = $payment->lines()->create($lineData);
        $payment->lines()->create($lineData + ['confirmed_at' => '2026-11-11 11:40:00']);
        $this->payment($otherBranch, $offset, $customer, $invoice, 'PAY-OTHER', '2026-11-11', 100)
            ->lines()->create($lineData);
        $this->payment($branch, $offset, $customer, $invoice, 'PAY-DRAFT', '2026-11-11', 100, 'draft')
            ->lines()->create($lineData);

        $url = '/api/integrations/unconfirmed-customer-payments';
        $this->getJson($url.'?branch_id='.$branch->id)->assertUnprocessable()
            ->assertJsonValidationErrors('external_branch');

        $this->withHeaders([
            'X-Accounting-Source' => 'bakingstore-branch-1',
            'X-External-Branch-Id' => '5',
        ])->getJson($url.'?branch_id='.$otherBranch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pending->id)
            ->assertJsonPath('data.0.external_order_id', 80646)
            ->assertJsonPath('data.0.branch_name', 'MDR Commonwealth')
            ->assertJsonPath('data.0.account.id', $wallet->id)
            ->assertJsonPath('data.0.amount', '100.0000');
    }

    public function test_it_lists_live_customer_collections_with_receiving_details_and_summary(): void
    {
        $user = User::factory()->create(['name' => 'Confirmer']);
        Sanctum::actingAs($user);
        [$branch, $offset, $wallet, $method, $customer, $invoice] = $this->references();

        $confirmed = $this->payment($branch, $offset, $customer, $invoice, 'PAY-CONFIRMED', '2026-11-11', 2540);
        $confirmed->lines()->create([
            'financial_account_id' => $wallet->id,
            'payment_method_id' => $method->id,
            'amount' => 2540,
            'reference' => 'GCASH-80646',
            'confirmed_at' => '2026-11-11 11:40:00',
            'confirmed_by' => $user->id,
        ]);

        $review = $this->payment($branch, $offset, $customer, $invoice, 'PAY-REVIEW', '2026-11-10', 100);
        $review->lines()->create([
            'financial_account_id' => $wallet->id,
            'payment_method_id' => $method->id,
            'amount' => 100,
        ]);

        $draft = $this->payment($branch, $offset, $customer, $invoice, 'PAY-DRAFT', '2026-11-11', 9000, 'draft');
        $draft->lines()->create([
            'financial_account_id' => $wallet->id,
            'payment_method_id' => $method->id,
            'amount' => 9000,
        ]);

        $response = $this->getJson('/api/collections?day_from=2026-11-10&day_to=2026-11-11')->assertOk()
            ->assertJsonPath('summary.total_volume', '2640.0000')
            ->assertJsonPath('summary.transaction_count', 2)
            ->assertJsonPath('summary.needs_review_count', 1)
            ->assertJsonPath('summary.posted_count', 1)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $confirmed->id)
            ->assertJsonPath('data.0.record_code', "CO-{$confirmed->id}-80646-20261111-B{$branch->id}")
            ->assertJsonPath('data.0.status', 'posted')
            ->assertJsonPath('data.0.branch.name', 'COMMONWEALTH')
            ->assertJsonPath('data.0.customer.name', 'A&A Pickle Sports Club Inc.')
            ->assertJsonPath('data.0.sales_invoice.external_order_id', 80646)
            ->assertJsonPath('data.0.receiving_lines.0.financial_account.name', 'GCash - Ced')
            ->assertJsonPath('data.0.receiving_lines.0.financial_account.masked_account_number', '•••• 5507')
            ->assertJsonPath('data.0.receiving_lines.0.payment_method.name', 'E-Wallet')
            ->assertJsonPath('data.0.receiving_lines.0.confirmed_by.name', 'Confirmer');

        $this->assertSame('GCASH-80646', $response->json('data.0.reference'));
    }

    public function test_it_defaults_to_the_current_day(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, $offset, $wallet, $method, $customer, $invoice] = $this->references();

        foreach ([today()->subDay()->toDateString() => 100, today()->toDateString() => 250] as $date => $amount) {
            $payment = $this->payment($branch, $offset, $customer, $invoice, 'PAY-'.$date, $date, $amount);
            $payment->lines()->create([
                'financial_account_id' => $wallet->id,
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'confirmed_at' => $date.' 12:00:00',
            ]);
        }

        $this->getJson('/api/collections')
            ->assertOk()
            ->assertJsonPath('period.day_from', today()->toDateString())
            ->assertJsonPath('period.day_to', today()->toDateString())
            ->assertJsonPath('summary.total_volume', '250.0000')
            ->assertJsonPath('summary.transaction_count', 1)
            ->assertJsonCount(1, 'data');
    }

    public function test_it_filters_collections_by_review_status_search_account_and_date(): void
    {
        Sanctum::actingAs(User::factory()->create());
        [$branch, $offset, $wallet, $method, $customer, $invoice] = $this->references();

        $payment = $this->payment($branch, $offset, $customer, $invoice, 'PAY-SEARCHABLE', '2026-11-11', 2540);
        $payment->lines()->create([
            'financial_account_id' => $wallet->id,
            'payment_method_id' => $method->id,
            'amount' => 2540,
            'reference' => 'MATCH-ME',
        ]);

        $this->getJson('/api/collections?status=review&search=MATCH-ME&financial_account_id='.$wallet->id.'&day_from=2026-11-11&day_to=2026-11-11')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $payment->id);

        $this->getJson('/api/collections?status=posted&search=does-not-exist')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('summary.transaction_count', 0);
    }

    public function test_it_validates_filters_and_requires_authentication(): void
    {
        $this->getJson('/api/collections')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/collections?status=unknown&day_from=2026-11-12&day_to=2026-11-11')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'day_to']);
    }

    private function references(): array
    {
        $asset = ChartAccount::create(['code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
        $offset = ChartAccount::create(['code' => '1200', 'name' => 'Accounts Receivable', 'type' => 'asset']);
        $branch = Branch::create([
            'code' => 'COMMONWEALTH',
            'name' => 'Commonwealth',
            'inventory_account_id' => $asset->id,
            'due_from_account_id' => $asset->id,
            'due_to_account_id' => $asset->id,
        ]);
        ShopBranchIntegration::create([
            'branch_id' => $branch->id,
            'source_key' => 'bakingstore-branch-1',
            'display_name' => 'MDR Commonwealth',
            'external_branch_id' => 5,
            'is_active' => true,
        ]);
        $wallet = FinancialAccount::create([
            'chart_account_id' => $asset->id,
            'kind' => 'e_wallet',
            'name' => 'GCash - Ced',
            'account_number' => '09171235507',
            'currency' => 'PHP',
            'usable_for_receipts' => true,
            'usable_for_payments' => true,
            'is_active' => true,
        ]);
        $method = PaymentMethod::create([
            'code' => 'EWALLET',
            'name' => 'E-Wallet',
            'type' => 'e_wallet',
            'is_active' => true,
        ]);
        $customer = Counterparty::create([
            'type' => 'customer',
            'code' => 'CUSTOMER-80646',
            'name' => 'A&A Pickle Sports Club Inc.',
        ]);
        $invoice = SalesInvoice::create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'number' => 'INV-80646',
            'invoice_date' => '2026-11-11',
            'currency' => 'PHP',
            'total_amount' => 2540,
            'status' => 'paid',
            'legacy_source' => 'bakingstore-branch-1.shop_order_transaction',
            'legacy_id' => 80646,
        ]);

        return [$branch, $offset, $wallet, $method, $customer, $invoice];
    }

    private function payment(
        Branch $branch,
        ChartAccount $offset,
        Counterparty $customer,
        SalesInvoice $invoice,
        string $number,
        string $date,
        int $amount,
        string $status = 'posted',
    ): Payment {
        return Payment::create([
            'number' => $number,
            'branch_id' => $branch->id,
            'type' => 'customer',
            'direction' => 'inflow',
            'counterparty_id' => $customer->id,
            'sales_invoice_id' => $invoice->id,
            'offset_account_id' => $offset->id,
            'payment_date' => $date,
            'currency' => 'PHP',
            'amount' => $amount,
            'status' => $status,
            'posted_at' => $status === 'posted' ? $date.' 12:00:00' : null,
        ]);
    }
}

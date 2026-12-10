<?php

namespace Tests\Feature;

use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\PaymentObligation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashForecastTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekly_forecast_is_default_and_combines_cash_with_known_payables(): void
    {
        CarbonImmutable::setTestNow('2026-12-05 09:00:00');
        Sanctum::actingAs(User::factory()->create());

        $cashLedger = ChartAccount::create(['code' => '1010', 'name' => 'Forecast Cash', 'type' => 'asset']);
        $account = FinancialAccount::create([
            'name' => 'Forecast Bank', 'kind' => 'bank_account', 'currency' => 'PHP',
            'chart_account_id' => $cashLedger->id, 'is_company_wide' => true,
            'usable_for_receipts' => true, 'usable_for_payments' => true,
            'is_active' => true,
        ]);
        $account->forceFill(['current_balance' => 10000, 'available_balance' => 10000])->save();
        PaymentObligation::create([
            'number' => 'CC-FORECAST-001', 'type' => 'credit_card_statement',
            'due_date' => '2026-12-06', 'currency' => 'PHP',
            'principal_amount' => 2500, 'status' => 'open',
        ]);

        $response = $this->getJson('/api/forecast/cash');

        $response->assertOk()
            ->assertJsonPath('granularity', 'weekly')
            ->assertJsonPath('current_available_money', 10000)
            ->assertJsonPath('periods.0.known_payables', 2500)
            ->assertJsonPath('periods.0.label', 'This week · Nov 30 – Dec 6, 2026')
            ->assertJsonCount(1, 'periods');

        $this->getJson('/api/forecast/cash?granularity=monthly')
            ->assertOk()
            ->assertJsonPath('granularity', 'monthly')
            ->assertJsonPath('scope', 'month')
            ->assertJsonPath('periods.0.label', 'This month · December 2026')
            ->assertJsonPath('periods.0.end', '2026-12-31')
            ->assertJsonCount(1, 'periods');

        $this->getJson('/api/forecast/cash?scope=month&month=2027-02')
            ->assertOk()
            ->assertJsonPath('scope', 'month')
            ->assertJsonPath('selected_month', '2027-02')
            ->assertJsonPath('periods.0.label', 'February 2027')
            ->assertJsonPath('periods.0.end', '2027-02-28');

        $this->getJson('/api/forecast/cash?scope=overall')
            ->assertOk()
            ->assertJsonPath('scope', 'overall')
            ->assertJsonPath('periods.0.key', 'overall');
    }
}

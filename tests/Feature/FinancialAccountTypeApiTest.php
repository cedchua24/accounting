<?php

namespace Tests\Feature;

use App\Models\FinancialAccountType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialAccountTypeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_the_possible_financial_account_types_with_requirements(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/financial-account-types')
            ->assertOk()
            ->assertJsonCount(5)
            ->assertJsonPath('0.code', 'cash')
            ->assertJsonPath('0.name', 'Cash')
            ->assertJsonPath('0.accounting_type', 'asset')
            ->assertJsonPath('0.requires_financial_institution', false)
            ->assertJsonPath('0.requires_account_number', false)
            ->assertJsonPath('0.supports_incoming', true)
            ->assertJsonPath('0.supports_outgoing', true)
            ->assertJsonCount(5, '0.allowed_applications')
            ->assertJsonPath('4.code', 'credit_card')
            ->assertJsonPath('4.accounting_type', 'liability')
            ->assertJsonPath('4.normal_balance', 'credit')
            ->assertJsonPath('4.supports_credit_limit', true)
            ->assertJsonPath('4.supports_incoming', false)
            ->assertJsonPath('4.supports_outgoing', false)
            ->assertJsonCount(2, '4.allowed_applications')
            ->assertJsonPath('4.allowed_applications.0.code', 'purchase_order_payment')
            ->assertJsonPath('4.allowed_applications.1.code', 'expense_payment');
    }

    public function test_it_filters_types_by_accounting_class_and_direction(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/financial-account-types?accounting_type=liability')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', 'credit_card');

        $this->getJson('/api/financial-account-types?direction=incoming')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonMissing(['code' => 'credit_card']);

        FinancialAccountType::where('code', 'cash')->update(['is_active' => false]);
        $this->getJson('/api/financial-account-types?active=0')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', 'cash');
    }
}

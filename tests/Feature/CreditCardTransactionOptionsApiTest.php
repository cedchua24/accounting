<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ChartAccount;
use App\Models\Counterparty;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CreditCardTransactionOptionsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_dropdown_lists_are_filtered_and_not_paginated(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $inventory = ChartAccount::create(['code' => 'OPT-INV', 'name' => 'Inventory', 'type' => 'asset']);
        $dueFrom = ChartAccount::create(['code' => 'OPT-DF', 'name' => 'Due From', 'type' => 'asset']);
        $dueTo = ChartAccount::create(['code' => 'OPT-DT', 'name' => 'Due To', 'type' => 'liability']);
        $expense = ChartAccount::create(['code' => 'OPT-EXP', 'name' => 'ZXQ Dropdown Expense', 'type' => 'expense']);
        $inactiveExpense = ChartAccount::create([
            'code' => 'OPT-OLD', 'name' => 'ZXQ Old Dropdown Expense', 'type' => 'expense', 'is_active' => false,
        ]);
        $branch = Branch::create([
            'code' => 'OPT-MAIN', 'name' => 'Main Transaction Branch',
            'inventory_account_id' => $inventory->id, 'due_from_account_id' => $dueFrom->id,
            'due_to_account_id' => $dueTo->id,
        ]);
        Branch::create([
            'code' => 'OPT-OLD-BRANCH', 'name' => 'Old Transaction Branch',
            'inventory_account_id' => $inventory->id, 'due_from_account_id' => $dueFrom->id,
            'due_to_account_id' => $dueTo->id, 'is_active' => false,
        ]);
        $cardMethod = PaymentMethod::create([
            'code' => 'OPT-CARD', 'name' => 'Corporate Credit Card', 'type' => 'credit_card',
        ]);
        PaymentMethod::create([
            'code' => 'OPT-CASH', 'name' => 'Cash', 'type' => 'cash',
        ]);
        $counterparty = Counterparty::create([
            'type' => 'supplier', 'code' => 'OPT-SUPPLIER', 'name' => 'Transaction Merchant',
        ]);
        Counterparty::create([
            'type' => 'supplier', 'code' => 'OPT-OLD-SUPPLIER', 'name' => 'Old Transaction Merchant',
            'is_active' => false,
        ]);

        $this->getJson('/api/branches/list?active=1&search=Main')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $branch->id)
            ->assertJsonMissingPath('current_page');

        $this->getJson('/api/chart-accounts/list?active=1&postable=1&type=expense&search=ZXQ')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $expense->id)
            ->assertJsonMissing(['id' => $inactiveExpense->id])
            ->assertJsonMissingPath('current_page');

        $this->getJson('/api/payment-methods/list?active=1&type=credit_card')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $cardMethod->id)
            ->assertJsonMissingPath('current_page');

        $this->getJson('/api/counterparties/list?active=1&search=Transaction')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $counterparty->id)
            ->assertJsonMissingPath('current_page');
    }
}

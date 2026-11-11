<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_account_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->text('description');
            $table->string('accounting_type', 20);
            $table->string('normal_balance', 10);
            $table->boolean('requires_financial_institution')->default(false);
            $table->boolean('requires_account_number')->default(false);
            $table->boolean('supports_credit_limit')->default(false);
            $table->boolean('supports_incoming')->default(true);
            $table->boolean('supports_outgoing')->default(true);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'display_order']);
        });

        $now = now();
        DB::table('financial_account_types')->insert([
            [
                'code' => 'cash',
                'name' => 'Cash',
                'description' => 'Physical cash on hand, including tills, petty cash, and branch cash funds.',
                'accounting_type' => 'asset',
                'normal_balance' => 'debit',
                'requires_financial_institution' => false,
                'requires_account_number' => false,
                'supports_credit_limit' => false,
                'supports_incoming' => true,
                'supports_outgoing' => true,
                'display_order' => 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'bank_account',
                'name' => 'Bank account',
                'description' => 'A savings, current, or deposit account used for receipts, transfers, and payments.',
                'accounting_type' => 'asset',
                'normal_balance' => 'debit',
                'requires_financial_institution' => true,
                'requires_account_number' => true,
                'supports_credit_limit' => false,
                'supports_incoming' => true,
                'supports_outgoing' => true,
                'display_order' => 20,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'checking_account',
                'name' => 'Checking account',
                'description' => 'A bank account that can issue cheques as well as receive and send bank transfers.',
                'accounting_type' => 'asset',
                'normal_balance' => 'debit',
                'requires_financial_institution' => true,
                'requires_account_number' => true,
                'supports_credit_limit' => false,
                'supports_incoming' => true,
                'supports_outgoing' => true,
                'display_order' => 30,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'e_wallet',
                'name' => 'E-wallet',
                'description' => 'A digital wallet such as GCash or Maya used for electronic receipts and payments.',
                'accounting_type' => 'asset',
                'normal_balance' => 'debit',
                'requires_financial_institution' => true,
                'requires_account_number' => true,
                'supports_credit_limit' => false,
                'supports_incoming' => true,
                'supports_outgoing' => true,
                'display_order' => 40,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'credit_card',
                'name' => 'Credit card',
                'description' => 'A revolving card liability used for purchases and expenses, then repaid from an asset account.',
                'accounting_type' => 'liability',
                'normal_balance' => 'credit',
                'requires_financial_institution' => true,
                'requires_account_number' => true,
                'supports_credit_limit' => true,
                'supports_incoming' => false,
                'supports_outgoing' => true,
                'display_order' => 50,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_account_types');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('financial_account_id')->nullable()->after('expense_item_id')
                ->constrained()->nullOnDelete();
            $table->foreignId('payment_obligation_id')->nullable()->after('financial_account_id')
                ->constrained()->nullOnDelete();
            $table->foreignId('financial_account_adjustment_id')->nullable()->after('payment_obligation_id')
                ->constrained()->nullOnDelete();
            $table->index(
                ['financial_account_id', 'payment_obligation_id'],
                'expenses_credit_card_statement_index'
            );
        });

        $categoryId = DB::table('expense_categories')->where('code', 'CREDIT_CARD_FEES')->value('id');
        $accountId = DB::table('chart_accounts')->where('code', 'CC-FEES-EXPENSE')->value('id');
        if ($categoryId && $accountId) {
            DB::table('expense_items')->updateOrInsert(
                ['system_key' => 'CREDIT_CARD_PENALTY'],
                [
                    'expense_category_id' => $categoryId,
                    'chart_account_id' => $accountId,
                    'code' => 'CREDIT_CARD_PENALTY',
                    'name' => 'Credit Card Penalty',
                    'details' => 'Penalty or late-payment charge included in a credit-card settlement.',
                    'is_hidden' => false,
                    'is_active' => true,
                    'display_order' => 50,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        $penaltyId = DB::table('expense_items')->where('system_key', 'CREDIT_CARD_PENALTY')->value('id');
        if ($penaltyId && ! DB::table('expenses')->where('expense_item_id', $penaltyId)->exists()) {
            DB::table('expense_items')->where('id', $penaltyId)->delete();
        }

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex('expenses_credit_card_statement_index');
            $table->dropConstrainedForeignId('financial_account_adjustment_id');
            $table->dropConstrainedForeignId('payment_obligation_id');
            $table->dropConstrainedForeignId('financial_account_id');
        });
    }
};

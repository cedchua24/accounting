<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('chart_accounts')->updateOrInsert(
            ['code' => 'PAYMENT-FEES'],
            [
                'name' => 'Bank and Payment Processing Fees',
                'type' => 'expense',
                'is_active' => true,
                'is_postable' => true,
                'description' => 'Bank, wallet, and transfer charges incurred while releasing customer refunds.',
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        $typeId = DB::table('expense_types')->where('code', 'FINANCIAL_COSTS')->value('id');
        $accountId = DB::table('chart_accounts')->where('code', 'PAYMENT-FEES')->value('id');
        if (! $typeId || ! $accountId) {
            return;
        }

        DB::table('expense_categories')->updateOrInsert(
            ['expense_type_id' => $typeId, 'code' => 'REFUND_FEES'],
            [
                'chart_account_id' => $accountId,
                'name' => 'Refund Transaction Fees',
                'description' => 'Bank and e-wallet charges incurred when returning money to customers.',
                'display_order' => 25,
                'is_active' => true,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        $categoryId = DB::table('expense_categories')
            ->where('expense_type_id', $typeId)
            ->where('code', 'REFUND_FEES')
            ->value('id');

        DB::table('expense_items')->updateOrInsert(
            ['system_key' => 'REFUND_TRANSACTION_FEE'],
            [
                'expense_category_id' => $categoryId,
                'chart_account_id' => $accountId,
                'code' => 'REFUND_TRANSACTION_FEE',
                'name' => 'Customer Refund Transaction Fee',
                'details' => 'Processing charge paid to a bank or e-wallet provider for a customer refund.',
                'is_hidden' => false,
                'is_active' => true,
                'display_order' => 10,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );
    }

    public function down(): void
    {
        DB::table('expense_items')->where('system_key', 'REFUND_TRANSACTION_FEE')->delete();
        DB::table('expense_categories')->where('code', 'REFUND_FEES')->delete();
    }
};

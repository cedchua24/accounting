<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $typeId = DB::table('expense_types')->where('code', 'FINANCIAL_COSTS')->value('id');
        $accountId = DB::table('chart_accounts')->where('code', 'BANK-FEES')->value('id');

        if (! $typeId || ! $accountId) {
            return;
        }

        DB::table('expense_categories')->updateOrInsert(
            ['expense_type_id' => $typeId, 'code' => 'CHEQUE'],
            [
                'chart_account_id' => $accountId,
                'name' => 'Cheque Fees and Charges',
                'description' => 'Cheque issuance, clearing, stop-payment, and returned-cheque charges.',
                'display_order' => 15,
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        $categoryId = DB::table('expense_categories')
            ->where('expense_type_id', $typeId)
            ->where('code', 'CHEQUE')
            ->value('id');

        DB::table('expense_items')->updateOrInsert(
            ['system_key' => 'CHEQUE_FEE'],
            [
                'expense_category_id' => $categoryId,
                'chart_account_id' => $accountId,
                'code' => 'CHEQUE_FEE',
                'name' => 'Cheque Fee',
                'details' => 'Bank fee related to cheque issuance, processing, clearing, return, or stop payment.',
                'is_hidden' => false,
                'is_active' => true,
                'display_order' => 10,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('expense_items')->where('system_key', 'CHEQUE_FEE')->delete();
        DB::table('expense_categories')->where('code', 'CHEQUE')->delete();
    }
};

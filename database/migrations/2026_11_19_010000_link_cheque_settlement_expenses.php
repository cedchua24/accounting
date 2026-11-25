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
            $table->foreignId('cheque_id')->nullable()->after('financial_account_adjustment_id')
                ->constrained()->nullOnDelete();
            $table->foreignId('cheque_settlement_id')->nullable()->after('cheque_id')
                ->constrained()->nullOnDelete();
        });

        $categoryId = DB::table('expense_categories')->where('code', 'CHEQUE')->value('id');
        $accountId = DB::table('chart_accounts')->where('code', 'BANK-FEES')->value('id');
        if (! $categoryId || ! $accountId) {
            return;
        }

        foreach ([
            ['CHEQUE_INTEREST', 'Cheque Interest', 'Interest charged when an issued cheque clears after its due date.', 20],
            ['CHEQUE_PENALTY', 'Cheque Penalty', 'Penalty or late charge included when clearing an overdue cheque.', 30],
        ] as [$key, $name, $details, $order]) {
            DB::table('expense_items')->updateOrInsert(
                ['system_key' => $key],
                [
                    'expense_category_id' => $categoryId,
                    'chart_account_id' => $accountId,
                    'code' => $key,
                    'name' => $name,
                    'details' => $details,
                    'is_hidden' => false,
                    'is_active' => true,
                    'display_order' => $order,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('expense_items')->whereIn('system_key', ['CHEQUE_INTEREST', 'CHEQUE_PENALTY'])->delete();
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cheque_settlement_id');
            $table->dropConstrainedForeignId('cheque_id');
        });
    }
};

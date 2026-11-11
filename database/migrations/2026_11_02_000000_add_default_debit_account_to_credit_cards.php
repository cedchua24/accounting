<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->foreignId('default_debit_account_id')
                ->nullable()
                ->after('chart_account_id')
                ->unique()
                ->constrained('chart_accounts')
                ->restrictOnDelete();
        });

        $expenseGroupId = DB::table('chart_account_groups')->where('code', 'EXPENSE')->value('id');

        DB::table('financial_accounts')
            ->where('kind', 'credit_card')
            ->whereNull('default_debit_account_id')
            ->orderBy('id')
            ->each(function (object $card) use ($expenseGroupId) {
                $suffix = $card->account_number_last4 ? " •••• {$card->account_number_last4}" : '';
                $ledgerId = DB::table('chart_accounts')->insertGetId([
                    'group_id' => $expenseGroupId,
                    'code' => 'CCEXP-'.str_pad((string) $card->id, 6, '0', STR_PAD_LEFT),
                    'name' => "Credit Card Charges — {$card->name}{$suffix}",
                    'type' => 'expense',
                    'parent_id' => null,
                    'description' => "Dedicated debit ledger for credit card financial account #{$card->id}.",
                    'is_postable' => true,
                    'display_order' => 500,
                    'is_active' => $card->is_active,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('financial_accounts')->where('id', $card->id)->update([
                    'default_debit_account_id' => $ledgerId,
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_debit_account_id');
        });
    }
};

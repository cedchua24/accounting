<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $assetGroupId = DB::table('chart_account_groups')->where('code', 'ASSET')->value('id');
        $liabilityGroupId = DB::table('chart_account_groups')->where('code', 'LIABILITY')->value('id');
        $assignedLedgerIds = [];

        DB::table('financial_accounts')->orderBy('id')->each(function ($account) use (
            &$assignedLedgerIds,
            $assetGroupId,
            $liabilityGroupId,
        ) {
            $ledger = DB::table('chart_accounts')->where('id', $account->chart_account_id)->first();
            $safeDedicatedCode = $ledger && (
                str_starts_with($ledger->code, 'LEGACY-FA-')
                || str_starts_with($ledger->code, 'LEGACY-RECEIPT-')
                || str_starts_with($ledger->code, 'FINACC-')
            );
            $expectedType = $account->kind === 'credit_card' ? 'liability' : 'asset';
            $mustCreateLedger = ! $ledger
                || isset($assignedLedgerIds[$account->chart_account_id])
                || ! $safeDedicatedCode
                || $ledger->type !== $expectedType;

            if ($mustCreateLedger) {
                $ledgerId = DB::table('chart_accounts')->insertGetId([
                    'group_id' => $expectedType === 'liability' ? $liabilityGroupId : $assetGroupId,
                    'code' => 'FINACC-TMP-'.$account->id.'-'.strtoupper(substr(md5((string) $account->id.microtime()), 0, 10)),
                    'name' => $this->ledgerName($account),
                    'type' => $expectedType,
                    'parent_id' => null,
                    'description' => "Dedicated ledger for financial account #{$account->id}.",
                    'is_postable' => true,
                    'display_order' => 500,
                    'is_active' => $account->is_active,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('financial_accounts')->where('id', $account->id)->update([
                    'chart_account_id' => $ledgerId,
                    'updated_at' => now(),
                ]);
            } else {
                $ledgerId = $ledger->id;
            }

            DB::table('chart_accounts')->where('id', $ledgerId)->update([
                'group_id' => $expectedType === 'liability' ? $liabilityGroupId : $assetGroupId,
                'code' => 'FINACC-'.str_pad((string) $account->id, 6, '0', STR_PAD_LEFT),
                'name' => $this->ledgerName($account),
                'type' => $expectedType,
                'description' => "Dedicated ledger for financial account #{$account->id}.",
                'is_postable' => true,
                'display_order' => 500,
                'is_active' => $account->is_active,
                'updated_at' => now(),
            ]);
            $assignedLedgerIds[$ledgerId] = true;
        });

        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->unique('chart_account_id', 'financial_accounts_chart_account_unique');
        });
    }

    public function down(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropUnique('financial_accounts_chart_account_unique');
        });
    }

    private function ledgerName(object $account): string
    {
        $label = match ($account->kind) {
            'cash' => 'Cash Account',
            'bank_account' => 'Bank Account',
            'checking_account' => 'Checking Account',
            'e_wallet' => 'E-Wallet',
            'credit_card' => 'Credit Card Payable',
        };
        $suffix = $account->account_number_last4 ? " •••• {$account->account_number_last4}" : '';

        return "{$label} — {$account->name}{$suffix}";
    }
};

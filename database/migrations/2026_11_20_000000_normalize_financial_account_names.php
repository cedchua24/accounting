<?php

use App\Models\FinancialAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $institutions = DB::table('financial_institutions')->pluck('name', 'id');

        DB::table('financial_accounts')
            ->select([
                'id', 'name', 'kind', 'financial_institution_id', 'chart_account_id',
                'default_debit_account_id', 'account_number_last4',
            ])
            ->orderBy('id')
            ->each(function ($account) use ($institutions): void {
                $name = FinancialAccount::normalizeAccountName(
                    $account->name,
                    $institutions->get($account->financial_institution_id),
                    $account->kind,
                );

                if ($name !== $account->name) {
                    DB::table('financial_accounts')->where('id', $account->id)->update([
                        'name' => $name,
                        'updated_at' => now(),
                    ]);
                }

                $lastFour = $account->account_number_last4 ? " •••• {$account->account_number_last4}" : '';
                $ledgerLabel = match ($account->kind) {
                    'cash' => 'Cash Account',
                    'bank_account' => 'Bank Account',
                    'checking_account' => 'Checking Account',
                    'e_wallet' => 'E-Wallet',
                    'credit_card' => 'Credit Card Payable',
                    default => 'Financial Account',
                };

                if ($account->chart_account_id) {
                    DB::table('chart_accounts')->where('id', $account->chart_account_id)->update([
                        'name' => "{$ledgerLabel} — {$name}{$lastFour}",
                        'updated_at' => now(),
                    ]);
                }

                if ($account->kind === 'credit_card' && $account->default_debit_account_id) {
                    DB::table('chart_accounts')->where('id', $account->default_debit_account_id)->update([
                        'name' => "Credit Card Charges — {$name}{$lastFour}",
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Institution prefixes cannot be restored safely because older records
        // used several inconsistent prefix formats.
    }
};

<?php

namespace App\Services;

use App\Models\ChartAccount;
use App\Models\ChartAccountGroup;
use App\Models\FinancialAccount;
use Illuminate\Support\Str;

class FinancialAccountLedgerService
{
    public function createTemporary(array $financialAccountData): ChartAccount
    {
        $kind = $financialAccountData['kind'];

        return ChartAccount::create([
            'group_id' => $this->groupId($kind),
            'code' => 'FINACC-TMP-'.Str::upper((string) Str::ulid()),
            'name' => $this->ledgerName(
                $kind,
                $financialAccountData['name'],
                $this->lastFour($financialAccountData['account_number'] ?? null),
            ),
            'type' => $this->accountType($kind),
            'description' => 'Dedicated ledger for a financial account.',
            'is_postable' => true,
            'display_order' => 500,
            'is_active' => $financialAccountData['is_active'] ?? true,
        ]);
    }

    public function synchronize(FinancialAccount $financialAccount): ChartAccount
    {
        $ledger = $financialAccount->chartAccount()->firstOrFail();
        $ledger->update([
            'group_id' => $this->groupId($financialAccount->kind),
            'code' => 'FINACC-'.str_pad((string) $financialAccount->id, 6, '0', STR_PAD_LEFT),
            'name' => $this->ledgerName(
                $financialAccount->kind,
                $financialAccount->name,
                $financialAccount->account_number_last4,
            ),
            'type' => $this->accountType($financialAccount->kind),
            'description' => "Dedicated ledger for financial account #{$financialAccount->id}.",
            'is_postable' => true,
            'display_order' => 500,
            'is_active' => $financialAccount->is_active ?? true,
        ]);

        return $ledger->fresh();
    }

    public function synchronizeDefaultDebitAccount(FinancialAccount $financialAccount): ?ChartAccount
    {
        if ($financialAccount->kind !== 'credit_card') {
            return null;
        }

        $ledger = $financialAccount->defaultDebitAccount;
        if (! $ledger) {
            $ledger = ChartAccount::create([
                'group_id' => ChartAccountGroup::where('code', 'EXPENSE')->value('id'),
                'code' => 'CCEXP-'.str_pad((string) $financialAccount->id, 6, '0', STR_PAD_LEFT),
                'name' => $this->creditCardDebitLedgerName($financialAccount),
                'type' => 'expense',
                'description' => "Dedicated debit ledger for credit card financial account #{$financialAccount->id}.",
                'is_postable' => true,
                'display_order' => 500,
                'is_active' => $financialAccount->is_active,
            ]);
            $financialAccount->update(['default_debit_account_id' => $ledger->id]);
        }

        $ledger->update([
            'group_id' => ChartAccountGroup::where('code', 'EXPENSE')->value('id'),
            'code' => 'CCEXP-'.str_pad((string) $financialAccount->id, 6, '0', STR_PAD_LEFT),
            'name' => $this->creditCardDebitLedgerName($financialAccount),
            'type' => 'expense',
            'description' => "Dedicated debit ledger for credit card financial account #{$financialAccount->id}.",
            'is_postable' => true,
            'display_order' => 500,
            'is_active' => $financialAccount->is_active,
        ]);

        return $ledger->fresh();
    }

    private function accountType(string $kind): string
    {
        return $kind === 'credit_card' ? 'liability' : 'asset';
    }

    private function groupId(string $kind): ?int
    {
        return ChartAccountGroup::where('code', $kind === 'credit_card' ? 'LIABILITY' : 'ASSET')->value('id');
    }

    private function ledgerName(string $kind, string $name, ?string $lastFour): string
    {
        $label = match ($kind) {
            'cash' => 'Cash Account',
            'bank_account' => 'Bank Account',
            'checking_account' => 'Checking Account',
            'e_wallet' => 'E-Wallet',
            'credit_card' => 'Credit Card Payable',
        };
        $suffix = $lastFour ? " •••• {$lastFour}" : '';

        return "{$label} — {$name}{$suffix}";
    }

    private function lastFour(?string $accountNumber): ?string
    {
        $normalized = preg_replace('/\s+/', '', trim((string) $accountNumber));

        return $normalized === '' ? null : substr($normalized, -4);
    }

    private function creditCardDebitLedgerName(FinancialAccount $financialAccount): string
    {
        $suffix = $financialAccount->account_number_last4
            ? " •••• {$financialAccount->account_number_last4}"
            : '';

        return "Credit Card Charges — {$financialAccount->name}{$suffix}";
    }
}

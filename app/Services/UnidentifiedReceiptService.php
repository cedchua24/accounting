<?php

namespace App\Services;

use App\Models\ChartAccount;
use App\Models\FinancialAccount;
use App\Models\UnidentifiedReceipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnidentifiedReceiptService
{
    public function create(array $data, ?int $userId): UnidentifiedReceipt
    {
        return DB::transaction(function () use ($data, $userId) {
            $account = FinancialAccount::query()->with('chartAccount')->lockForUpdate()->findOrFail($data['financial_account_id']);
            $this->assertAccountCanReceive($account, $data['payment_type']);

            $receipt = UnidentifiedReceipt::create([
                ...$data,
                'currency' => $account->currency,
                'status' => 'open',
                'created_by' => $userId,
            ]);
            $receipt->update([
                'record_code' => sprintf('UR-%d-%s', $receipt->id, $receipt->receipt_date->format('Ymd')),
            ]);

            $suspense = ChartAccount::firstOrCreate(
                ['code' => 'UNIDENTIFIED_RECEIPTS'],
                [
                    'name' => 'Unidentified Receipts',
                    'type' => 'liability',
                    'description' => 'Temporary holding account for real deposits that have not yet been matched to a source transaction.',
                    'is_postable' => true,
                    'is_active' => true,
                ]
            );

            $entry = $receipt->journalEntries()->create([
                'kind' => 'account_balance_adjustment',
                'number' => 'JE-'.$receipt->record_code,
                'entry_date' => $receipt->receipt_date,
                'memo' => 'Unidentified receipt: '.($receipt->external_reference ?: $receipt->sender_name ?: 'source pending'),
                'created_by' => $userId,
            ]);
            $entry->lines()->createMany([
                [
                    'branch_id' => null,
                    'chart_account_id' => $account->chart_account_id,
                    'debit' => $receipt->amount,
                    'credit' => 0,
                    'description' => 'Unidentified deposit received in '.$account->name,
                ],
                [
                    'branch_id' => null,
                    'chart_account_id' => $suspense->id,
                    'debit' => 0,
                    'credit' => $receipt->amount,
                    'description' => 'Temporary unidentified-receipts liability',
                ],
            ]);

            return $receipt->fresh($this->relations());
        });
    }

    public function resolve(UnidentifiedReceipt $receipt, array $data, ?int $userId): UnidentifiedReceipt
    {
        return DB::transaction(function () use ($receipt, $data, $userId) {
            $receipt = UnidentifiedReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'Only an open unidentified receipt can be reversed.']);
            }

            $original = $receipt->journalEntries()
                ->where('kind', 'account_balance_adjustment')
                ->with('lines')
                ->firstOrFail();
            if ($data['resolution_type'] === 'personal') {
                $suspense = ChartAccount::where('code', 'UNIDENTIFIED_RECEIPTS')->firstOrFail();
                $personal = ChartAccount::firstOrCreate(
                    ['code' => 'OWNER_PERSONAL_FUNDS'],
                    [
                        'name' => 'Owner Personal Funds',
                        'type' => 'liability',
                        'description' => 'Personal money belonging to the owner that is held in a tracked financial account.',
                        'is_postable' => true,
                        'is_active' => true,
                    ]
                );
                $resolution = $receipt->journalEntries()->create([
                    'kind' => 'account_balance_adjustment',
                    'number' => 'RES-'.$receipt->record_code,
                    'entry_date' => $data['resolution_date'],
                    'memo' => $data['resolution_reason'],
                    'created_by' => $userId,
                ]);
                $resolution->lines()->createMany([
                    [
                        'branch_id' => null,
                        'chart_account_id' => $suspense->id,
                        'debit' => $receipt->amount,
                        'credit' => 0,
                        'description' => 'Resolve unidentified receipt as owner personal money',
                    ],
                    [
                        'branch_id' => null,
                        'chart_account_id' => $personal->id,
                        'debit' => 0,
                        'credit' => $receipt->amount,
                        'description' => 'Owner personal funds held in financial account',
                    ],
                ]);
            } else {
                $reversal = $receipt->journalEntries()->create([
                    'kind' => 'account_balance_adjustment_reversal',
                    'number' => 'REV-'.$receipt->record_code,
                    'entry_date' => $data['resolution_date'],
                    'memo' => $data['resolution_reason'],
                    'created_by' => $userId,
                ]);
                $reversal->lines()->createMany($original->lines->map(fn ($line) => [
                    'branch_id' => $line->branch_id,
                    'chart_account_id' => $line->chart_account_id,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'description' => 'Reversal: '.$line->description,
                ])->all());
            }

            $receipt->update([
                'status' => match ($data['resolution_type']) {
                    'customer_payment' => 'matched',
                    'personal' => 'personal',
                    default => 'cancelled',
                },
                'resolution_type' => $data['resolution_type'],
                'resolution_reference' => $data['resolution_reference'] ?? null,
                'resolution_reason' => $data['resolution_reason'],
                'resolved_by' => $userId,
                'resolved_at' => now(),
            ]);

            return $receipt->fresh($this->relations());
        });
    }

    private function assertAccountCanReceive(FinancialAccount $account, string $paymentType): void
    {
        if (! $account->is_active
            || ! $account->usable_for_receipts
            || ! in_array($account->kind, ['cash', 'bank_account', 'checking_account', 'e_wallet'], true)
            || $account->chartAccount?->type !== 'asset') {
            throw ValidationException::withMessages([
                'financial_account_id' => 'Select an active cash, bank, checking, or e-wallet account enabled for receipts.',
            ]);
        }

        $validKinds = match ($paymentType) {
            'cash' => ['cash'],
            'e_wallet' => ['e_wallet'],
            'bank_transfer' => ['bank_account', 'checking_account'],
            default => [],
        };
        if (! in_array($account->kind, $validKinds, true)) {
            throw ValidationException::withMessages([
                'financial_account_id' => 'The selected financial account does not match the payment type.',
            ]);
        }
    }

    private function relations(): array
    {
        return [
            'financialAccount.institution',
            'journalEntries.lines.chartAccount', 'createdBy', 'resolvedBy',
        ];
    }
}

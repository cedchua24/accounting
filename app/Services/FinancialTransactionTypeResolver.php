<?php

namespace App\Services;

use App\Models\JournalLine;
use App\Models\TransactionType;

class FinancialTransactionTypeResolver
{
    public function code(JournalLine $line): string
    {
        $entry = $line->entry;

        if (in_array($entry->kind, ['account_transfer', 'account_transfer_reversal'], true)) {
            $transfer = $entry->financialAccountTransfer;
            $sourceChartAccountId = $transfer?->sourceAccount?->chart_account_id;
            $code = (int) $line->chart_account_id === (int) $sourceChartAccountId
                ? 'ACCOUNT_TRANSFER_SEND'
                : 'ACCOUNT_TRANSFER_RECEIVE';

            return $entry->kind === 'account_transfer_reversal' ? 'REVERSAL_'.$code : $code;
        }

        if (in_array($entry->kind, ['account_balance_adjustment', 'account_balance_adjustment_reversal'], true)) {
            $code = $entry->financialAccountAdjustment?->payment_obligation_id
                ? 'CREDIT_CARD_SOA_ADJUSTMENT'
                : 'BALANCE_ADJUSTMENT';

            return $entry->kind === 'account_balance_adjustment_reversal' ? 'REVERSAL_'.$code : $code;
        }

        if (in_array($entry->kind, ['customer_refund', 'customer_refund_reversal'], true)) {
            return $entry->kind === 'customer_refund_reversal' ? 'REVERSAL_CUSTOMER_REFUND' : 'CUSTOMER_REFUND';
        }

        if (in_array($entry->kind, ['end_of_day_settlement', 'end_of_day_reversal'], true)) {
            return $entry->kind === 'end_of_day_reversal' ? 'REVERSAL_COLLECTION_TRANSFER' : 'COLLECTION_TRANSFER';
        }

        if ($entry->payment) {
            $code = match ($entry->payment->type) {
                'customer' => 'CUSTOMER_PAYMENT',
                'purchase_order' => 'PURCHASE_ORDER_PAYMENT',
                'expense' => 'EXPENSE_PAYMENT',
                default => $entry->payment->allocations->contains(
                    fn ($allocation) => $allocation->obligation?->type === 'credit_card_statement'
                ) ? 'CREDIT_CARD_PAYMENT' : 'DIRECT_PAYMENT',
            };

            return $entry->kind === 'reversal' ? 'REVERSAL_'.$code : $code;
        }

        if ($entry->loanPayment) {
            return $entry->loanPayment->loan?->direction === 'lent' ? 'LOAN_COLLECTION' : 'LOAN_PAYMENT';
        }

        return 'OTHER';
    }

    public function id(JournalLine $line): int
    {
        return (int) TransactionType::where('code', $this->code($line))->value('id');
    }
}

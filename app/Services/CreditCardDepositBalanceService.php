<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\Payment;

class CreditCardDepositBalanceService
{
    /**
     * Return the posted funding payments and their remaining, explicitly
     * unallocated credit for a credit-card account.
     *
     * A card transaction must never consume this balance. Only an explicit
     * payment or settle-from-balance action may create payment allocations.
     */
    public function summary(FinancialAccount $creditCard, bool $lockForUpdate = false): array
    {
        $query = Payment::query()
            ->where('type', 'chart_account')
            ->where('direction', 'outflow')
            ->where('status', 'posted')
            ->where('offset_account_id', $creditCard->chart_account_id)
            ->where('currency', $creditCard->currency)
            ->withSum('allocations', 'amount')
            ->orderBy('payment_date')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $payments = $query->get();
        $depositedAmount = $payments->reduce(
            fn (string $total, Payment $payment) => bcadd($total, (string) $payment->amount, 4),
            '0.0000'
        );
        $depositBalance = $payments->reduce(function (string $total, Payment $payment) {
            $unused = bcsub(
                (string) $payment->amount,
                (string) ($payment->allocations_sum_amount ?? 0),
                4
            );

            return bccomp($unused, '0.0000', 4) === 1
                ? bcadd($total, $unused, 4)
                : $total;
        }, '0.0000');

        return [
            'payments' => $payments,
            'deposited_amount' => $depositedAmount,
            'deposit_balance' => $depositBalance,
        ];
    }
}

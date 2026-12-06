<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cheque;
use App\Models\CustomerPaymentExcessAllocation;
use App\Models\FinancialAccount;
use App\Models\LoanInstallment;
use App\Models\Payment;
use App\Models\PaymentObligation;
use App\Models\SalesInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class ForecastController extends Controller
{
    private const LIQUID_ACCOUNT_KINDS = ['cash', 'bank_account', 'checking_account', 'e_wallet'];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'granularity' => ['nullable', Rule::in(['monthly', 'weekly'])],
        ]);

        $granularity = $filters['granularity'] ?? 'weekly';

        $today = CarbonImmutable::today();
        $periods = $this->forecastPeriods($today, $granularity);
        $forecastEnd = CarbonImmutable::parse($periods->last()['end']);

        $historyStart = $today->startOfMonth()->subMonths(6);
        $historyEnd = $today->startOfMonth()->subDay();
        $historyDays = max(1, $historyStart->diffInDays($historyEnd) + 1);

        $historicalSales = (float) SalesInvoice::query()
            ->where('status', '!=', 'cancelled')
            ->whereBetween('invoice_date', [$historyStart->toDateString(), $historyEnd->toDateString()])
            ->sum('total_amount');
        $historicalCollections = (float) Payment::query()
            ->where('status', 'posted')->where('direction', 'inflow')->where('type', 'customer')
            ->whereBetween('payment_date', [$historyStart->toDateString(), $historyEnd->toDateString()])
            ->sum('amount');
        $historicalPayments = (float) Payment::query()
            ->where('status', 'posted')->where('direction', 'outflow')
            ->whereBetween('payment_date', [$historyStart->toDateString(), $historyEnd->toDateString()])
            ->sum('amount');

        $monthlySales = $historicalSales > 0 ? ($historicalSales / $historyDays) * 30.4375 : 0.0;
        $collectionRate = $historicalSales > 0 ? min(1.0, max(0.0, $historicalCollections / $historicalSales)) : 1.0;
        $paymentRate = $historicalSales > 0 ? min(2.0, max(0.0, $historicalPayments / $historicalSales)) : 0.0;

        $knownPayables = $this->knownPayables($today, $forecastEnd);
        $periods = $periods->map(function (array $period, int $index) use ($knownPayables) {
            $items = $knownPayables->filter(function (array $payable) use ($period, $index) {
                $date = $payable['due_date'];
                if ($index === 0 && $date < $period['start']) {
                    return true;
                }

                return $date >= $period['start'] && $date <= $period['end'];
            });
            $byType = $items->groupBy('type')->map(fn (Collection $records) => round($records->sum('amount'), 2));

            return [
                ...$period,
                'known_payables' => round($items->sum('amount'), 2),
                'payable_count' => $items->count(),
                'payable_items' => $items->sortBy('due_date')->values(),
                'payables_by_type' => [
                    'credit_cards' => (float) ($byType['credit_cards'] ?? 0),
                    'loans' => (float) ($byType['loans'] ?? 0),
                    'cheques' => (float) ($byType['cheques'] ?? 0),
                    'delivery_fees' => (float) ($byType['delivery_fees'] ?? 0),
                ],
            ];
        });

        $availableAccounts = FinancialAccount::query()
            ->whereIn('kind', self::LIQUID_ACCOUNT_KINDS)
            ->where('is_active', true)
            ->with('institution:id,name')
            ->orderByDesc('current_balance')
            ->get()
            ->map(fn (FinancialAccount $account) => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->kind,
                'institution' => $account->institution?->name,
                'masked_account_number' => $account->masked_account_number,
                'available_balance' => round(max(0, (float) $account->current_balance), 2),
            ])
            ->filter(fn (array $account) => $account['available_balance'] > 0)
            ->values();
        $currentCash = (float) $availableAccounts->sum('available_balance');

        return response()->json([
            'as_of' => $today->toDateString(),
            'granularity' => $granularity,
            'current_available_money' => round($currentCash, 2),
            'liquid_account_count' => FinancialAccount::query()->whereIn('kind', self::LIQUID_ACCOUNT_KINDS)->where('is_active', true)->count(),
            'available_accounts' => $availableAccounts,
            'history' => [
                'day_from' => $historyStart->toDateString(),
                'day_to' => $historyEnd->toDateString(),
                'sales' => round($historicalSales, 2),
                'collections' => round($historicalCollections, 2),
                'payments' => round($historicalPayments, 2),
                'monthly_sales_average' => round($monthlySales, 2),
                'collection_rate' => round($collectionRate, 4),
                'sales_linked_payment_rate' => round($paymentRate, 4),
            ],
            'scenario_factors' => [
                'conservative' => 0.8,
                'expected' => 1.0,
                'optimistic' => 1.2,
            ],
            'periods' => $periods->values(),
        ]);
    }

    private function forecastPeriods(CarbonImmutable $today, string $granularity): Collection
    {
        $periods = collect();
        $start = $today;
        $end = $granularity === 'weekly' ? $start->endOfWeek() : $start->endOfMonth();
        $calendarStart = $granularity === 'weekly' ? $today->startOfWeek() : $today->startOfMonth();
        $periods->push([
            'key' => $today->format($granularity === 'weekly' ? 'o-\WW' : 'Y-m'),
            'label' => $granularity === 'weekly'
                ? 'This week · '.$calendarStart->format('M j').' – '.$end->format('M j, Y')
                : 'This month · '.$today->format('F Y'),
            'start' => $start->toDateString(),
            'calendar_start' => $calendarStart->toDateString(),
            'end' => $end->toDateString(),
            'days' => $start->diffInDays($end) + 1,
        ]);

        return $periods;
    }

    private function knownPayables(CarbonImmutable $today, CarbonImmutable $forecastEnd): Collection
    {
        $items = collect();

        PaymentObligation::query()
            ->whereIn('status', ['open', 'partially_paid', 'overdue'])
            ->whereDate('due_date', '<=', $forecastEnd->toDateString())
            ->withSum(['allocations as posted_amount' => fn ($query) => $query
                ->whereHas('payment', fn ($payment) => $payment->where('status', 'posted'))], 'amount')
            ->get()
            ->each(function (PaymentObligation $obligation) use ($items) {
                $amount = max(0, (float) $obligation->principal_amount + (float) $obligation->interest_amount
                    + (float) $obligation->fee_amount + (float) $obligation->adjustment_amount
                    - (float) ($obligation->posted_amount ?? 0));
                if ($amount > 0) {
                    $items->push([
                        'type' => 'credit_cards', 'due_date' => $obligation->due_date->toDateString(), 'amount' => $amount,
                        'title' => $obligation->number ?: 'Credit-card statement',
                    ]);
                }
            });

        LoanInstallment::query()
            ->whereDate('due_date', '<=', $forecastEnd->toDateString())
            ->whereHas('loan', fn ($query) => $query->where('direction', 'borrowed')->where('status', 'active'))
            ->with(['allocations.payment', 'loan:id,number'])
            ->get()
            ->each(function (LoanInstallment $installment) use ($items) {
                $paid = $installment->allocations
                    ->filter(fn ($allocation) => $allocation->payment?->status === 'posted')
                    ->sum(fn ($allocation) => (float) $allocation->principal_amount + (float) $allocation->interest_amount);
                $amount = max(0, (float) $installment->principal_due + (float) $installment->interest_due - $paid);
                if ($amount > 0) {
                    $items->push([
                        'type' => 'loans', 'due_date' => $installment->due_date->toDateString(), 'amount' => $amount,
                        'title' => ($installment->loan?->number ?: 'Loan').' · Installment '.$installment->installment_number,
                    ]);
                }
            });

        Cheque::query()->outstanding()->whereDate('due_date', '<=', $forecastEnd->toDateString())->get()
            ->each(fn (Cheque $cheque) => $items->push([
                'type' => 'cheques', 'due_date' => $cheque->due_date->toDateString(), 'amount' => (float) $cheque->amount,
                'title' => $cheque->cheque_number ?: 'Unnumbered cheque',
            ]));

        CustomerPaymentExcessAllocation::query()
            ->where('purpose', 'delivery_fee')->whereIn('status', ['held', 'partially_settled'])
            ->with('payment:id,payment_date')
            ->get()
            ->each(function (CustomerPaymentExcessAllocation $allocation) use ($items, $today, $forecastEnd) {
                $amount = max(0, (float) $allocation->amount - (float) $allocation->settled_amount);
                $dueDate = $allocation->payment?->payment_date?->toDateString() ?? $today->toDateString();
                if ($amount > 0 && $dueDate <= $forecastEnd->toDateString()) {
                    $items->push([
                        'type' => 'delivery_fees', 'due_date' => $dueDate, 'amount' => $amount,
                        'title' => ($allocation->provider_name ?: 'Delivery provider').' fee',
                    ]);
                }
            });

        return $items;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CollectionController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['posted', 'review'])],
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'financial_account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'day_from' => ['nullable', 'date_format:Y-m-d'],
            'day_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:day_from'],
            'sort' => ['nullable', Rule::in(['latest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $dayFrom = $filters['day_from'] ?? $filters['day_to'] ?? now()->toDateString();
        $dayTo = $filters['day_to'] ?? $dayFrom;

        $query = Payment::query()
            ->where('type', 'customer')
            ->where('direction', 'inflow')
            ->where('status', 'posted')
            ->whereHas('lines')
            ->when($filters['branch_id'] ?? null, fn (Builder $builder, int $branchId) => $builder->where('branch_id', $branchId))
            ->when($filters['financial_account_id'] ?? null, fn (Builder $builder, int $accountId) => $builder
                ->whereHas('lines', fn (Builder $lines) => $lines->where('financial_account_id', $accountId)))
            ->whereDate('payment_date', '>=', $dayFrom)
            ->whereDate('payment_date', '<=', $dayTo)
            ->when(trim((string) ($filters['search'] ?? '')), function (Builder $builder, string $search) {
                $term = '%'.$search.'%';
                $builder->where(function (Builder $matches) use ($term) {
                    $matches->where('number', 'like', $term)
                        ->orWhere('memo', 'like', $term)
                        ->orWhereHas('branch', fn (Builder $branch) => $branch->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('counterparty', fn (Builder $customer) => $customer->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('salesInvoice', fn (Builder $invoice) => $invoice->where('number', 'like', $term)->orWhere('legacy_id', 'like', $term))
                        ->orWhereHas('lines', fn (Builder $lines) => $lines
                            ->where('reference', 'like', $term)
                            ->orWhereHas('financialAccount', fn (Builder $account) => $account->where('name', 'like', $term))
                            ->orWhereHas('paymentMethod', fn (Builder $method) => $method->where('name', 'like', $term)));
                });
            });

        $summaryQuery = clone $query;
        $reviewCount = (clone $summaryQuery)->whereHas('lines', fn (Builder $lines) => $lines->whereNull('confirmed_at'))->count();
        $postedCount = (clone $summaryQuery)->whereDoesntHave('lines', fn (Builder $lines) => $lines->whereNull('confirmed_at'))->count();
        $summary = [
            'total_volume' => number_format((float) (clone $summaryQuery)->sum('amount'), 4, '.', ''),
            'transaction_count' => (clone $summaryQuery)->count(),
            'needs_review_count' => $reviewCount,
            'posted_count' => $postedCount,
        ];

        $query->when(($filters['status'] ?? null) === 'review', fn (Builder $builder) => $builder
            ->whereHas('lines', fn (Builder $lines) => $lines->whereNull('confirmed_at')))
            ->when(($filters['status'] ?? null) === 'posted', fn (Builder $builder) => $builder
                ->whereDoesntHave('lines', fn (Builder $lines) => $lines->whereNull('confirmed_at')));

        $sortDirection = ($filters['sort'] ?? 'latest') === 'oldest' ? 'asc' : 'desc';
        $collections = $query
            ->with([
                'branch:id,code,name',
                'counterparty:id,code,name',
                'salesInvoice:id,number,legacy_source,legacy_id',
                'lines.financialAccount:id,financial_institution_id,kind,name,account_number_last4',
                'lines.financialAccount.institution:id,code,name',
                'lines.paymentMethod:id,code,name,type',
                'lines.confirmedBy:id,name,username',
            ])
            ->orderBy('payment_date', $sortDirection)
            ->orderBy('id', $sortDirection)
            ->paginate($filters['per_page'] ?? 15)
            ->through(fn (Payment $payment) => $this->present($payment));

        return response()->json([
            ...$collections->toArray(),
            'summary' => $summary,
            'period' => ['day_from' => $dayFrom, 'day_to' => $dayTo],
        ]);
    }

    private function present(Payment $payment): array
    {
        $needsReview = $payment->lines->contains(fn ($line) => $line->confirmed_at === null);
        $references = $payment->lines->pluck('reference')->filter()->unique()->values();

        return [
            'id' => $payment->id,
            'number' => $payment->number,
            'record_code' => $payment->record_code,
            'payment_date' => $payment->payment_date->toDateString(),
            'received_at' => ($payment->posted_at ?? $payment->created_at)?->toIso8601String(),
            'currency' => $payment->currency,
            'amount' => number_format((float) $payment->amount, 4, '.', ''),
            'status' => $needsReview ? 'review' : 'posted',
            'reference' => $references->first(),
            'references' => $references,
            'memo' => $payment->memo,
            'branch' => $payment->branch,
            'customer' => $payment->counterparty,
            'sales_invoice' => $payment->salesInvoice ? [
                'id' => $payment->salesInvoice->id,
                'number' => $payment->salesInvoice->number,
                'source' => $payment->salesInvoice->legacy_source,
                'external_order_id' => $payment->salesInvoice->legacy_id,
            ] : null,
            'receiving_lines' => $payment->lines->map(fn ($line) => [
                'id' => $line->id,
                'amount' => number_format((float) $line->amount, 4, '.', ''),
                'reference' => $line->reference,
                'confirmed_at' => $line->confirmed_at?->toIso8601String(),
                'confirmed_by' => $line->confirmedBy,
                'financial_account' => $line->financialAccount,
                'payment_method' => $line->paymentMethod,
            ])->values(),
        ];
    }
}

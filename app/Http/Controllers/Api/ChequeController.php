<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreChequeRequest;
use App\Models\Cheque;
use App\Models\FinancialAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ChequeController extends Controller
{
    private const RELATIONS = ['branch', 'financialAccount.institution', 'counterparty', 'payment'];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'status' => ['nullable', Rule::in(['pending', 'deposited', 'paid', 'bounced', 'cancelled', 'outstanding', 'overdue'])],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        return $this->filteredQuery($filters)
            ->with(self::RELATIONS)
            ->orderByRaw("CASE WHEN status IN ('pending', 'deposited') THEN 0 ELSE 1 END")
            ->orderBy('due_date')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function summary(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
        ]);
        $query = $this->filteredQuery($filters);
        $today = today()->toDateString();

        $amounts = (clone $query)->outstanding()
            ->select('currency', DB::raw('COUNT(*) AS cheque_count'), DB::raw('SUM(amount) AS amount'))
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn ($row) => [
                'currency' => $row->currency,
                'cheque_count' => (int) $row->cheque_count,
                'amount' => number_format((float) $row->amount, 4, '.', ''),
            ]);

        return [
            'as_of' => $today,
            'counts' => [
                'overdue' => (clone $query)->outstanding()->whereDate('due_date', '<', $today)->count(),
                'due_today' => (clone $query)->outstanding()->whereDate('due_date', $today)->count(),
                'upcoming' => (clone $query)->outstanding()->whereDate('due_date', '>', $today)->count(),
                'paid' => (clone $query)->where('status', 'paid')->count(),
                'bounced' => (clone $query)->where('status', 'bounced')->count(),
            ],
            'outstanding_by_currency' => $amounts,
        ];
    }

    public function banks(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $search = $filters['search'] ?? null;
        unset($filters['search']);
        $filters['status'] = 'outstanding';
        $today = today();

        $accounts = $this->filteredQuery($filters)
            ->whereNotNull('financial_account_id')
            ->with('financialAccount.institution', 'financialAccount.ownerBranch')
            ->orderBy('due_date')
            ->get()
            ->groupBy('financial_account_id')
            ->map(function ($cheques) use ($today) {
                $account = $cheques->first()->financialAccount;

                return [
                    'financial_account_id' => $account->id,
                    'account_name' => $account->name,
                    'masked_account_number' => $account->masked_account_number,
                    'currency' => $account->currency,
                    'institution' => $account->institution,
                    'owner_branch' => $account->ownerBranch,
                    'outstanding_count' => $cheques->count(),
                    'overdue_count' => $cheques->filter(fn ($cheque) => $cheque->due_date->isBefore($today))->count(),
                    'due_today_count' => $cheques->filter(fn ($cheque) => $cheque->due_date->isToday())->count(),
                    'upcoming_count' => $cheques->filter(fn ($cheque) => $cheque->due_date->isAfter($today))->count(),
                    'outstanding_amount' => number_format((float) $cheques->sum('amount'), 4, '.', ''),
                    'nearest_due_date' => $cheques->first()->due_date->toDateString(),
                ];
            })
            ->when($search, fn ($accounts, $value) => $accounts->filter(fn ($account) => str_contains(
                strtolower(($account['institution']?->name ?? '').' '.$account['account_name'].' '.($account['masked_account_number'] ?? '')),
                strtolower($value),
            )))
            ->sortBy(fn ($account) => strtolower(($account['institution']?->name ?? '').' '.$account['account_name']))
            ->values();

        return [
            'as_of' => $today->toDateString(),
            'data' => $accounts,
        ];
    }

    public function bankDues(Request $request, FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'checking_account', 404, 'Cheque dues are only available for checking accounts.');
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'due_status' => ['nullable', Rule::in(['outstanding', 'overdue', 'due_today', 'upcoming'])],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $filters['status'] = 'outstanding';
        $today = today();
        $query = $this->filteredQuery($filters)
            ->where('financial_account_id', $financialAccount->id);

        match ($filters['due_status'] ?? 'outstanding') {
            'overdue' => $query->whereDate('due_date', '<', $today),
            'due_today' => $query->whereDate('due_date', $today),
            'upcoming' => $query->whereDate('due_date', '>', $today),
            default => $query,
        };

        $summaryQuery = clone $query;
        $cheques = $query->with(self::RELATIONS)
            ->orderBy('due_date')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 15);

        return [
            'as_of' => $today->toDateString(),
            'bank_account' => $financialAccount->load('institution', 'ownerBranch'),
            'due_status' => $filters['due_status'] ?? 'outstanding',
            'total_due_amount' => number_format((float) $summaryQuery->sum('amount'), 4, '.', ''),
            'cheques' => $cheques,
        ];
    }

    public function store(StoreChequeRequest $request)
    {
        $data = $request->validated();
        $data['created_by'] = $request->user()->id;

        return response()->json(Cheque::create($data)->load(self::RELATIONS), 201);
    }

    public function show(Cheque $cheque)
    {
        return $cheque->load(self::RELATIONS);
    }

    public function update(StoreChequeRequest $request, Cheque $cheque)
    {
        abort_if($cheque->status === 'cancelled', 409, 'A cancelled cheque cannot be edited.');
        $cheque->update($request->validated());

        return $cheque->fresh(self::RELATIONS);
    }

    public function markPaid(Request $request, Cheque $cheque)
    {
        abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'Only an outstanding cheque can be marked paid.');
        $data = $request->validate([
            'payment_date' => ['required', 'date', 'after_or_equal:'.$cheque->issue_date->toDateString()],
            'payment_id' => ['nullable', 'exists:payments,id'],
            'notes' => ['nullable', 'string'],
        ]);
        $data['status'] = 'paid';
        $cheque->update($data);

        return $cheque->fresh(self::RELATIONS);
    }

    public function destroy(Cheque $cheque)
    {
        abort_if($cheque->status === 'paid', 409, 'A paid cheque cannot be deleted.');
        $cheque->delete();

        return response()->noContent();
    }

    private function filteredQuery(array $filters)
    {
        return Cheque::query()
            ->when($filters['branch_id'] ?? null, fn ($query, $value) => $query->where('branch_id', $value))
            ->when(($filters['status'] ?? null) === 'outstanding', fn ($query) => $query->outstanding())
            ->when(($filters['status'] ?? null) === 'overdue', fn ($query) => $query->outstanding()->whereDate('due_date', '<', today()))
            ->when(isset($filters['status']) && ! in_array($filters['status'], ['outstanding', 'overdue'], true), fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['due_from'] ?? null, fn ($query, $value) => $query->whereDate('due_date', '>=', $value))
            ->when($filters['due_to'] ?? null, fn ($query, $value) => $query->whereDate('due_date', '<=', $value))
            ->when($filters['search'] ?? null, fn ($query, $value) => $query->where(function ($search) use ($value) {
                $search->where('cheque_number', 'like', "%{$value}%")
                    ->orWhereHas('counterparty', fn ($counterparty) => $counterparty->where('name', 'like', "%{$value}%"));
            }));
    }
}

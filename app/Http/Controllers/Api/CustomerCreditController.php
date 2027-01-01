<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CustomerPaymentExcessAllocation;
use App\Models\FinancialAccount;
use App\Models\Payment;
use App\Services\ExternalBranchResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerCreditController extends Controller
{
    private const FUNDING_METHOD = "CASE WHEN sources.method_count > 1 THEN 'Mixed payment methods'
        ELSE COALESCE(payment_methods.name, 'Unknown payment method') END";

    private const MIXED_FUNDING_ACCOUNTS = 'CASE WHEN sources.account_count > 1 THEN 1 ELSE 0 END';

    public function index(Request $request)
    {
        return $this->listing($request);
    }

    public function movementHistory(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $movements = DB::query()->fromSub($this->movements(), 'movements')
            ->leftJoin('counterparties', 'counterparties.id', '=', 'movements.customer_id')
            ->leftJoin('branches', 'branches.id', '=', 'movements.branch_id')
            ->when($filters['branch_id'] ?? null, fn (Builder $query, $branch) => $query->where('movements.branch_id', $branch));

        $page = $this->withFundingSources($movements, 'movements.payment_id')
            ->select('movements.movement_id', 'movements.movement_date as date', 'movements.event',
                'movements.amount', 'movements.currency', 'movements.order_number as order',
                'counterparties.name as customer', 'branches.name as branch')
            ->selectRaw("CASE WHEN movements.event = 'applied' THEN 'Customer Credit'
                ELSE (".self::FUNDING_METHOD.") END as payment_method")
            ->orderByDesc('movements.movement_date')->orderByDesc('movements.recorded_at')
            ->orderByDesc('movements.journal_id')->orderByDesc('movements.event_order')->orderByDesc('movements.movement_id')
            ->paginate(25)
            ->through(function ($row) {
                $row->id = $row->event.'-'.$row->movement_id;
                $row->amount = bcadd((string) $row->amount, '0', 4);
                unset($row->movement_id);

                return $row;
            });

        return response()->json($page);
    }

    public function byPaymentMethod(Request $request)
    {
        $filters = $request->validate(['branch_id' => ['sometimes', 'integer', 'min:1']]);
        $branchId = $filters['branch_id'] ?? null;
        $applied = DB::table('customer_credit_applications as applications')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'applications.sales_invoice_id')
            ->when($branchId, fn (Builder $query) => $query->where('invoices.branch_id', $branchId))
            ->select('invoices.customer_id', 'invoices.branch_id', 'invoices.currency')
            ->selectRaw('SUM(applications.amount) as amount')
            ->groupBy('invoices.customer_id', 'invoices.branch_id', 'invoices.currency');

        $remaining = DB::query()->fromSub($this->postedFunding($branchId), 'funding')
            ->leftJoinSub($applied, 'applied', function ($join) {
                $join->on('applied.customer_id', '=', 'funding.customer_id')
                    ->on('applied.branch_id', '=', 'funding.branch_id')
                    ->on('applied.currency', '=', 'funding.currency');
            })
            ->select('funding.payment_id', 'funding.currency', 'funding.amount')
            ->selectRaw('CASE
                WHEN COALESCE(applied.amount, 0) <= funding.funded_before THEN funding.amount
                WHEN applied.amount >= funding.funded_before + funding.amount THEN 0
                ELSE funding.funded_before + funding.amount - applied.amount
            END as available');

        $results = $this->withFundingSources(DB::query()->fromSub($remaining, 'credit'), 'credit.payment_id')
            ->leftJoin('financial_institutions as institutions', 'institutions.id', '=', 'accounts.financial_institution_id')
            ->leftJoin('user_accounts as holders', 'holders.id', '=', 'accounts.account_holder')
            ->select('credit.currency', 'accounts.id as account_id', 'accounts.name as account_name', 'accounts.kind as account_kind',
                'holders.name as account_holder_name', 'accounts.account_number_last4', 'institutions.name as institution_name')
            ->selectRaw(self::MIXED_FUNDING_ACCOUNTS.' as mixed_accounts')
            ->selectRaw(self::FUNDING_METHOD.' as payment_method')
            ->selectRaw('SUM(credit.amount) as funded, SUM(credit.available) as available')
            ->groupBy('credit.currency', 'payment_method', 'mixed_accounts', 'accounts.id', 'accounts.name', 'accounts.kind',
                'holders.name', 'accounts.account_number_last4', 'institutions.name')
            ->orderBy('credit.currency')->orderByDesc('available')->orderBy('payment_method')->orderBy('accounts.id')
            ->get()->map(fn ($row) => [
                'payment_method' => $row->payment_method,
                'mixed_accounts' => (bool) $row->mixed_accounts,
                'financial_account' => $row->account_id === null ? null : [
                    'id' => $row->account_id,
                    'name' => $row->account_name,
                    'kind' => $row->account_kind,
                    'institution_name' => $row->institution_name,
                    'account_holder_name' => $row->account_holder_name,
                    'account_number_last4' => $row->account_number_last4,
                ],
                'currency' => $row->currency,
                'funded' => bcadd((string) $row->funded, '0', 4),
                'used' => bcsub((string) $row->funded, (string) $row->available, 4),
                'available' => bcadd((string) $row->available, '0', 4),
            ]);

        $totals = $results->groupBy('currency')->map(fn ($rows, $currency) => [
            'currency' => $currency,
            'available' => $rows->reduce(fn ($total, $row) => bcadd($total, $row['available'], 4), '0.0000'),
        ])->values();

        return response()->json(['data' => $results, 'totals' => $totals]);
    }

    public function paymentMethodHistory(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'payment_method' => ['required', 'string', 'max:255'],
            'account' => ['required', 'regex:/^(?:[1-9][0-9]*|mixed|unknown)$/'],
            'currency' => ['required', 'string', 'size:3'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $account = (string) $filters['account'];
        $branchId = $filters['branch_id'] ?? null;
        $receiptMovements = DB::query()->fromSub($this->movements(), 'receipts')->whereIn('event', ['added', 'voided']);
        $events = $receiptMovements->unionAll($this->attributedCreditUses($branchId));
        $movements = DB::query()->fromSub($events, 'movements')
            ->where('movements.currency', strtoupper($filters['currency']))
            ->when($branchId, fn (Builder $query) => $query->where('movements.branch_id', $branchId));
        $history = $this->withFundingSources($movements, 'movements.payment_id')
            ->whereRaw('('.self::FUNDING_METHOD.') = ?', [$filters['payment_method']]);
        if (ctype_digit($account)) {
            $history->where('accounts.id', $account);
        } else {
            $history->whereNull('accounts.id')
                ->whereRaw('('.self::MIXED_FUNDING_ACCOUNTS.') = ?', [$account === 'mixed' ? 1 : 0]);
        }

        $balance = bcadd((string) (clone $history)->sum('movements.amount'), '0', 4);
        $page = $history
            ->leftJoin('counterparties', 'counterparties.id', '=', 'movements.customer_id')
            ->leftJoin('branches', 'branches.id', '=', 'movements.branch_id')
            ->select('movements.movement_id', 'movements.event', 'movements.movement_date as date',
                'movements.order_number as order', 'counterparties.name as customer', 'branches.name as branch')
            ->selectRaw('SUM(movements.amount) as amount')
            ->groupBy('movements.movement_id', 'movements.event', 'movements.movement_date', 'movements.order_number',
                'counterparties.name', 'branches.name', 'movements.recorded_at', 'movements.journal_id', 'movements.event_order')
            ->orderByDesc('movements.movement_date')->orderByDesc('movements.recorded_at')->orderByDesc('movements.journal_id')
            ->orderByDesc('movements.event_order')->orderByDesc('movements.movement_id')->paginate(25)
            ->through(function ($row) {
                $row->id = $row->event.'-'.$row->movement_id;
                $row->amount = bcadd((string) $row->amount, '0', 4);
                unset($row->movement_id);

                return $row;
            });
        $financialAccount = ctype_digit($account)
            ? FinancialAccount::with('institution:id,name', 'userAccount:id,name')
                ->select('id', 'name', 'kind', 'financial_institution_id', 'account_holder', 'account_number_last4')->find($account)
            : null;

        return response()->json($page->toArray() + ['financial_account' => $financialAccount, 'balance' => $balance]);
    }

    private function postedFunding(?int $branchId): Builder
    {
        return DB::table('customer_payment_excess_allocations as allocations')
            ->join('payments', 'payments.id', '=', 'allocations.payment_id')
            ->where('allocations.purpose', CustomerPaymentExcessAllocation::PURPOSE_CUSTOMER_CREDIT)
            ->where('payments.status', 'posted')
            ->when($branchId, fn (Builder $query) => $query->where('payments.branch_id', $branchId))
            ->select('allocations.payment_id', 'payments.counterparty_id as customer_id', 'payments.branch_id', 'allocations.currency', 'allocations.amount')
            ->selectRaw('COALESCE(SUM(allocations.amount) OVER (
                PARTITION BY payments.counterparty_id, payments.branch_id, allocations.currency
                ORDER BY payments.posted_at, payments.id, allocations.id
                ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
            ), 0) as funded_before');
    }

    private function attributedCreditUses(?int $branchId): Builder
    {
        // Match each use to the overlapping portion of each posted funding amount, in posting order.
        $uses = DB::table('customer_credit_applications as applications')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'applications.sales_invoice_id')
            ->join('journal_entries as journals', 'journals.id', '=', 'applications.journal_entry_id')
            ->when($branchId, fn (Builder $query) => $query->where('invoices.branch_id', $branchId))
            ->select('invoices.customer_id', 'invoices.branch_id', 'invoices.currency', 'applications.id as movement_id',
                'invoices.number as order_number', 'applications.created_at as recorded_at', 'applications.amount', 'journals.id as journal_id')
            ->selectRaw('DATE(journals.entry_date) as movement_date')
            ->selectRaw('COALESCE(SUM(applications.amount) OVER (
                PARTITION BY invoices.customer_id, invoices.branch_id, invoices.currency
                ORDER BY applications.id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
            ), 0) as used_before');

        return DB::query()->fromSub($uses, 'uses')
            ->joinSub($this->postedFunding($branchId), 'funding', function ($join) {
                $join->on('uses.customer_id', '=', 'funding.customer_id')
                    ->on('uses.branch_id', '=', 'funding.branch_id')
                    ->on('uses.currency', '=', 'funding.currency')
                    ->whereRaw('uses.used_before < funding.funded_before + funding.amount')
                    ->whereRaw('funding.funded_before < uses.used_before + uses.amount');
            })
            ->select('uses.customer_id', 'uses.branch_id', 'uses.currency', 'uses.movement_id', 'funding.payment_id',
                'uses.order_number', 'uses.movement_date', 'uses.recorded_at')
            ->selectRaw("2 as event_order, 'applied' as event,
                (CASE WHEN uses.used_before > funding.funded_before THEN uses.used_before ELSE funding.funded_before END)
                - (CASE WHEN uses.used_before + uses.amount < funding.funded_before + funding.amount
                    THEN uses.used_before + uses.amount ELSE funding.funded_before + funding.amount END) as amount")
            ->addSelect('uses.journal_id');
    }

    private function withFundingSources(Builder $query, string $paymentId): Builder
    {
        $sources = DB::table('payment_lines')->select('payment_id')->groupBy('payment_id')
            ->selectRaw('COUNT(DISTINCT payment_method_id) as method_count, MIN(payment_method_id) as method_id')
            ->selectRaw('COUNT(DISTINCT financial_account_id) as account_count, MIN(financial_account_id) as account_id');

        return $query->leftJoinSub($sources, 'sources', 'sources.payment_id', '=', $paymentId)
            ->leftJoin('payment_methods', function ($join) {
                $join->on('payment_methods.id', '=', 'sources.method_id')->where('sources.method_count', 1);
            })
            ->leftJoin('financial_accounts as accounts', function ($join) {
                $join->on('accounts.id', '=', 'sources.account_id')->where('sources.account_count', 1);
            });
    }

    public function branchIndex(Request $request, ExternalBranchResolver $branches)
    {
        $branch = $branches->fromHeaders($request);
        abort_unless($branch, 422, 'The Accounting branch configuration is required.');

        return $this->listing($request, $branch);
    }

    private function listing(Request $request, ?Branch $branch = null)
    {
        $filters = $request->validate([
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $search = trim($filters['search'] ?? '');
        $balances = DB::query()->fromSub($this->movements(), 'movements')
            ->join('counterparties', 'counterparties.id', '=', 'movements.customer_id')
            ->join('branches', 'branches.id', '=', 'movements.branch_id')
            ->when($branch?->id ?? $filters['branch_id'] ?? null, fn (Builder $query, $branchId) => $query->where('movements.branch_id', $branchId))
            ->when($search !== '', fn (Builder $query) => $query->where('counterparties.name', 'like', '%'.$search.'%'))
            ->select('movements.customer_id', 'movements.branch_id', 'movements.currency', 'counterparties.name as customer', 'branches.name as branch')
            ->selectRaw('SUM(movements.amount) as balance')
            ->groupBy('movements.customer_id', 'movements.branch_id', 'movements.currency', 'counterparties.name', 'branches.name');

        $totals = DB::query()->fromSub(clone $balances, 'balances')->select('currency')
            ->selectRaw('SUM(balance) as balance')->groupBy('currency')->orderBy('currency')->get()
            ->map(fn ($row) => ['currency' => $row->currency, 'balance' => bcadd((string) $row->balance, '0', 4)]);

        $page = $balances->orderByDesc('balance')->orderBy('customer')
            ->orderBy('movements.customer_id')->orderBy('movements.branch_id')->orderBy('movements.currency')
            ->paginate($filters['per_page'] ?? 20)
            ->through(function ($row) {
                $row->balance = bcadd((string) $row->balance, '0', 4);

                return $row;
            });

        return response()->json($page->toArray() + ['totals' => $totals, 'branch_name' => $branch?->name]);
    }

    public function history(Request $request)
    {
        return $this->creditHistory($request);
    }

    public function branchHistory(Request $request, ExternalBranchResolver $branches)
    {
        $branch = $branches->fromHeaders($request);
        abort_unless($branch, 422, 'The Accounting branch configuration is required.');

        return $this->creditHistory($request, $branch);
    }

    private function creditHistory(Request $request, ?Branch $branch = null)
    {
        $wallet = $request->validate([
            'customer_id' => ['required', 'integer', 'min:1'],
            'branch_id' => [$branch ? 'sometimes' : 'required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'size:3'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $branchId = $branch?->id ?? $wallet['branch_id'];
        $movements = DB::query()->fromSub($this->movements(), 'movements')
            ->where('customer_id', $wallet['customer_id'])
            ->where('branch_id', $branchId)
            ->where('currency', strtoupper($wallet['currency']));
        $history = (clone $movements)->select('movements.*')->selectRaw(
            'SUM(amount) OVER (ORDER BY movement_date, recorded_at, journal_id, event_order, movement_id
                ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) as running_balance'
        );
        $entries = DB::query()->fromSub($history, 'credit_history')
            ->orderByDesc('movement_date')->orderByDesc('recorded_at')->orderByDesc('journal_id')
            ->orderByDesc('event_order')->orderByDesc('movement_id');
        $paged = isset($wallet['page']) || isset($wallet['per_page']);
        $page = $paged ? $entries->paginate($wallet['per_page'] ?? 25) : null;
        $rows = $page?->getCollection() ?? $entries->get();
        $payments = Payment::with('lines.paymentMethod')
            ->whereIn('id', $rows->pluck('payment_id')->filter()->unique()->values())->get()->keyBy('id');

        $historyRows = $rows->map(function ($row) use ($payments) {
            $paymentMethods = $row->event === 'applied'
                ? ['Customer credit']
                : ($payments->get($row->payment_id)?->lines->pluck('paymentMethod.name')->filter()->unique()->values()->all() ?? []);

            return [
                'id' => $row->event.'-'.$row->movement_id,
                'date' => $row->movement_date,
                'event' => $row->event,
                'order' => $row->order_number,
                'payment_methods' => $paymentMethods,
                'amount' => bcadd((string) $row->amount, '0', 4),
                'balance' => bcadd((string) $row->running_balance, '0', 4),
            ];
        });

        if ($page) {
            $page->setCollection($historyRows);
        }

        return response()->json(($page?->toArray() ?? ['data' => $historyRows]) + [
            'balance' => bcadd((string) $movements->sum('amount'), '0', 4),
            'customer' => $branch ? null : DB::table('counterparties')->where('id', $wallet['customer_id'])->value('name'),
            'branch' => $branch?->name ?? DB::table('branches')->where('id', $branchId)->value('name'),
        ]);
    }

    private function movements(): Builder
    {
        $receipts = DB::table('customer_payment_excess_allocations as allocations')
            ->join('payments', 'payments.id', '=', 'allocations.payment_id')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'allocations.sales_invoice_id')
            ->where('allocations.purpose', CustomerPaymentExcessAllocation::PURPOSE_CUSTOMER_CREDIT)
            ->selectRaw('payments.counterparty_id as customer_id, payments.branch_id, allocations.currency,
                allocations.id as movement_id, payments.id as payment_id, invoices.number as order_number');

        $added = (clone $receipts)->whereIn('payments.status', ['posted', 'voided'])
            ->selectRaw("DATE(payments.payment_date) as movement_date, payments.posted_at as recorded_at,
                1 as event_order, 'added' as event, allocations.amount as amount")
            ->selectSub($this->paymentJournal('payment'), 'journal_id');
        $voided = $receipts->where('payments.status', 'voided')
            ->selectRaw("DATE(COALESCE(payments.voided_at, payments.payment_date)) as movement_date,
                payments.voided_at as recorded_at, 3 as event_order, 'voided' as event, -allocations.amount as amount")
            ->selectSub($this->paymentJournal('reversal'), 'journal_id');
        $applied = DB::table('customer_credit_applications as applications')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'applications.sales_invoice_id')
            ->join('journal_entries as journals', 'journals.id', '=', 'applications.journal_entry_id')
            ->selectRaw("invoices.customer_id, invoices.branch_id, invoices.currency,
                applications.id as movement_id, NULL as payment_id, invoices.number as order_number,
                DATE(journals.entry_date) as movement_date, applications.created_at as recorded_at,
                2 as event_order, 'applied' as event, -applications.amount as amount, journals.id as journal_id");

        return $added->unionAll($voided)->unionAll($applied);
    }

    private function paymentJournal(string $kind): Builder
    {
        return DB::table('journal_entries')->selectRaw('MIN(id)')
            ->whereColumn('payment_id', 'payments.id')->where('kind', $kind);
    }
}

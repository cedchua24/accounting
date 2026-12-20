<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UnidentifiedReceipt;
use App\Services\UnidentifiedReceiptService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UnidentifiedReceiptController extends Controller
{
    public function __construct(private UnidentifiedReceiptService $receipts) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'financial_account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'payment_type' => ['nullable', Rule::in(['cash', 'e_wallet', 'bank_transfer'])],
            'status' => ['nullable', Rule::in(['open', 'matched', 'personal', 'cancelled'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $base = UnidentifiedReceipt::query();
        $this->applyFilters($base, $filters, false);
        $summary = [
            'open_amount' => bcadd((string) (clone $base)->where('status', 'open')->sum('amount'), '0', 4),
            'open_received' => bcadd((string) (clone $base)->where('status', 'open')->where('amount', '>', 0)->sum('amount'), '0', 4),
            'open_deducted' => bcsub('0.0000', (string) (clone $base)->where('status', 'open')->where('amount', '<', 0)->sum('amount'), 4),
            'open_count' => (clone $base)->where('status', 'open')->count(),
            'matched_amount' => bcadd((string) (clone $base)->where('status', 'matched')->sum('amount'), '0', 4),
            'personal_amount' => bcadd((string) (clone $base)->where('status', 'personal')->sum('amount'), '0', 4),
            'cancelled_amount' => bcadd((string) (clone $base)->where('status', 'cancelled')->sum('amount'), '0', 4),
        ];

        $query = UnidentifiedReceipt::query()->with($this->relations());
        $this->applyFilters($query, $filters, true);
        $records = $query->latest('receipt_date')->latest('id')->paginate($filters['per_page'] ?? 20);

        return response()->json(['summary' => $summary, 'records' => $records]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'payment_type' => ['required', Rule::in(['cash', 'e_wallet', 'bank_transfer'])],
            'receipt_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'not_in:0'],
            'sender_name' => ['nullable', 'string', 'max:255'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json($this->receipts->create($data, $request->user()?->id), 201);
    }

    public function show(UnidentifiedReceipt $unidentifiedReceipt)
    {
        return $unidentifiedReceipt->load($this->relations());
    }

    public function resolve(Request $request, UnidentifiedReceipt $unidentifiedReceipt)
    {
        $data = $request->validate([
            'resolution_type' => ['required', Rule::in(['customer_payment', 'personal', 'cancelled'])],
            'resolution_date' => ['required', 'date'],
            'resolution_reference' => [
                Rule::requiredIf($request->input('resolution_type') === 'customer_payment'),
                'nullable', 'string', 'max:120',
            ],
            'resolution_reason' => ['required', 'string', 'max:255'],
        ]);

        return $this->receipts->resolve($unidentifiedReceipt, $data, $request->user()?->id);
    }

    private function applyFilters(Builder $query, array $filters, bool $includeStatus): void
    {
        $query
            ->when($filters['financial_account_id'] ?? null, fn ($q, $id) => $q->where('financial_account_id', $id))
            ->when($filters['payment_type'] ?? null, fn ($q, $type) => $q->where('payment_type', $type))
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('receipt_date', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('receipt_date', '<=', $date))
            ->when($filters['search'] ?? null, function ($q, $search) {
                $q->where(fn ($scope) => $scope
                    ->where('record_code', 'like', "%{$search}%")
                    ->orWhere('sender_name', 'like', "%{$search}%")
                    ->orWhere('external_reference', 'like', "%{$search}%"));
            });
        if ($includeStatus && ($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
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

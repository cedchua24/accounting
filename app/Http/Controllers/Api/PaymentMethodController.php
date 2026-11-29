<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentMethodRequest;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentMethodController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->filters($request);

        return $this->query($filters)->orderBy('name')->paginate();
    }

    public function list(Request $request)
    {
        $filters = $this->filters($request);

        return $this->query($filters)->orderBy('name')->get();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StorePaymentMethodRequest $request)
    {
        return response()->json(PaymentMethod::create($request->validated()), 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(PaymentMethod $paymentMethod)
    {
        return $paymentMethod;
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StorePaymentMethodRequest $request, PaymentMethod $paymentMethod)
    {
        $paymentMethod->update($request->validated());

        return $paymentMethod->fresh();
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PaymentMethod $paymentMethod)
    {
        $paymentMethod->delete();

        return response()->noContent();
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'type' => ['nullable', Rule::in(['cash', 'bank_transfer', 'cheque', 'credit_card', 'e_wallet', 'other'])],
            'active' => ['nullable', 'boolean'],
            'creates_obligation' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function query(array $filters)
    {
        return PaymentMethod::query()
            ->whereNotIn('code', PaymentMethod::HIDDEN_OPERATIONAL_CODES)
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when(array_key_exists('active', $filters), fn ($query) => $query->where('is_active', $filters['active']))
            ->when(array_key_exists('creates_obligation', $filters), fn ($query) => $query->where('creates_obligation', $filters['creates_obligation']))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(
                fn ($match) => $match->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
            ));
    }
}

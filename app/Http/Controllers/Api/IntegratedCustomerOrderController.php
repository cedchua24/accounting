<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreIntegratedCustomerPaymentRequest;
use App\Services\ExternalBranchResolver;
use App\Services\IntegratedCustomerOrderService;
use Illuminate\Http\Request;

class IntegratedCustomerOrderController extends Controller
{
    public function __construct(private IntegratedCustomerOrderService $orders) {}

    public function show(Request $request)
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:50'],
            'external_order_id' => ['required', 'integer', 'min:1'],
        ]);
        $summary = $this->orders->find($data['source'], (int) $data['external_order_id']);

        return $summary ? response()->json($summary) : response()->json(['data' => [], 'total_payment' => '0.0000', 'balance' => null]);
    }

    public function summaries(Request $request)
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:50'],
            'external_order_ids' => ['required', 'array', 'max:500'],
            'external_order_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);

        return response()->json([
            'data' => $this->orders->findMany($data['source'], $data['external_order_ids']),
        ]);
    }

    public function refundCandidates(Request $request)
    {
        $data = $request->validate([
            'source' => ['sometimes', 'string', 'max:50'],
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'orders' => ['sometimes', 'array', 'max:500'],
            'orders.*.external_order_id' => ['required', 'integer', 'min:1', 'distinct'],
            'orders.*.order_date' => ['required', 'date_format:Y-m-d'],
            'orders.*.order_total' => ['required', 'numeric', 'min:0'],
        ]);

        $source = $data['source'] ?? 'bakingstore-branch-1';
        $candidates = array_key_exists('orders', $data)
            ? $this->orders->refundCandidates($source, $data['orders'])
            : $this->orders->refundCandidatesFromBranch(
                $data['branch_id'] ?? null,
                $data['source'] ?? null,
                $data['date_from'] ?? null,
                $data['date_to'] ?? null,
            );

        return response()->json([
            'data' => $candidates,
            'total_count' => count($candidates),
            'code' => 200,
            'message' => 'Successfully fetched online shop order transactions for refund',
        ]);
    }

    public function store(StoreIntegratedCustomerPaymentRequest $request, ExternalBranchResolver $branches)
    {
        $data = $request->validated();
        $branch = $branches->forIntegratedWrite($request, $data['source'], (int) $data['external_branch_id']);

        return response()->json($this->orders->recordPayment($data, $request->user()->id, $branch), 201);
    }

    public function paymentReport(Request $request)
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:50'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        return response()->json($this->orders->paymentReport(
            $data['source'],
            $data['date_from'],
            $data['date_to'],
        ));
    }

    public function availableCredit(Request $request, ExternalBranchResolver $branches)
    {
        $data = $request->validate([
            'external_customer_id' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'size:3'],
        ]);
        $integration = $branches->integrationFromHeaders($request);
        abort_unless($integration, 422, 'The Accounting branch configuration is required.');

        return response()->json(['available_credit' => $this->orders->availableCredit(
            $integration->source_key, (int) $data['external_customer_id'], $integration->branch, strtoupper($data['currency']),
        )]);
    }

    public function applyCredit(Request $request, ExternalBranchResolver $branches)
    {
        $data = $request->validate([
            'external_customer_id' => ['required', 'integer', 'min:1'],
            'external_order_id' => ['required', 'integer', 'min:1'],
            'order_number' => ['nullable', 'string', 'max:50'],
            'order_date' => ['required', 'date'],
            'order_total' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $integration = $branches->integrationFromHeaders($request);
        abort_unless($integration, 422, 'The Accounting branch configuration is required.');
        $data['source'] = $integration->source_key;
        $data['currency'] = strtoupper($data['currency']);

        return response()->json($this->orders->applyCredit($data, $integration->branch, $request->user()->id), 201);
    }
}

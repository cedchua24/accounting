<?php

namespace App\Services;

use App\Models\ShopBranchIntegration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class BranchCustomerOrderGateway
{
    public function refundOrders(
        ?int $branchId = null,
        ?string $source = null,
        ?int $transactionId = null,
        array $transactionIds = [],
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): array {
        $integration = $this->integration($branchId, $source);
        $apiBaseUrl = rtrim(trim((string) $integration->api_base_url), '/');
        $integrationKey = trim((string) config('services.bakingstore.integration_key'));

        if ($apiBaseUrl === '') {
            throw ValidationException::withMessages([
                'branch_id' => 'The selected branch does not have a Baking Store API URL configured.',
            ]);
        }

        if ($integrationKey === '') {
            throw ValidationException::withMessages([
                'branch_id' => 'The Baking Store integration key is not configured.',
            ]);
        }

        $payload = array_filter([
            'transaction_id' => $transactionId,
            'transaction_ids' => $transactionIds ?: null,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ], fn ($value) => $value !== null && $value !== '');

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-Accounting-Integration-Key' => $integrationKey])
                ->timeout(10)
                ->post($apiBaseUrl.'/integrations/accounting/customer-order-refund-candidates', $payload);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'branch_id' => 'The selected branch API is temporarily unavailable.',
            ]);
        }

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'branch_id' => $response->json('message') ?: 'The selected branch could not provide its customer orders.',
            ]);
        }

        $orders = $response->json('data');
        if (! is_array($orders)) {
            throw ValidationException::withMessages([
                'branch_id' => 'The selected branch returned an invalid customer-order response.',
            ]);
        }

        return collect($orders)
            ->filter(fn ($order) => is_array($order)
                && isset($order['external_order_id'], $order['order_date'], $order['order_total']))
            ->map(fn (array $order) => [
                'external_order_id' => (int) $order['external_order_id'],
                'order_date' => (string) $order['order_date'],
                'order_total' => (string) $order['order_total'],
            ])
            ->values()
            ->all();
    }

    private function integration(?int $branchId, ?string $source): ShopBranchIntegration
    {
        $query = ShopBranchIntegration::query()
            ->where('is_active', true)
            ->whereHas('branch', fn ($branch) => $branch->where('is_active', true));

        if ($branchId) {
            $query->where('branch_id', $branchId);
        } elseif (filled($source)) {
            $query->where('source_key', $source);
        } else {
            throw ValidationException::withMessages([
                'branch_id' => 'Choose a branch before loading refundable customer orders.',
            ]);
        }

        $integration = $query->first();
        if (! $integration) {
            throw ValidationException::withMessages([
                'branch_id' => 'The selected branch is not mapped to an active Baking Store integration.',
            ]);
        }

        return $integration;
    }
}

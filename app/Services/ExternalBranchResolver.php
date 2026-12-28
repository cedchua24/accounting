<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ShopBranchIntegration;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ExternalBranchResolver
{
    public function fromHeaders(Request $request): ?Branch
    {
        return $this->integrationFromHeaders($request)?->branch;
    }

    public function forIntegratedWrite(Request $request, string $source, int $externalBranchId): ?Branch
    {
        $integration = $this->integrationFromHeaders($request);
        if ($integration) {
            if ($integration->source_key !== $source) {
                throw ValidationException::withMessages([
                    'source' => 'The transaction source must match the configured Accounting source.',
                ]);
            }

            return $integration->branch;
        }

        // Calls from older integrations may omit branch headers. Configured
        // sources still have to use one of their existing branch mappings.
        if (ShopBranchIntegration::where('source_key', $source)->exists()) {
            return $this->activeIntegration($source, $externalBranchId)->branch;
        }

        return null;
    }

    public function integrationFromHeaders(Request $request): ?ShopBranchIntegration
    {
        $source = trim((string) $request->header('X-Accounting-Source', ''));
        $externalBranchId = trim((string) $request->header('X-External-Branch-Id', ''));

        if ($source === '' && $externalBranchId === '') {
            return null;
        }

        if ($source === '' || $externalBranchId === '' || ! ctype_digit($externalBranchId)) {
            throw ValidationException::withMessages([
                'external_branch' => 'Both X-Accounting-Source and a numeric X-External-Branch-Id header are required.',
            ]);
        }

        $sourceKey = str_ends_with($source, '.shop') ? substr($source, 0, -5) : $source;

        return $this->activeIntegration($sourceKey, (int) $externalBranchId);
    }

    private function activeIntegration(string $source, int $externalBranchId): ShopBranchIntegration
    {
        $integration = ShopBranchIntegration::query()
            ->with('branch')
            ->where('source_key', $source)
            ->where('external_branch_id', $externalBranchId)
            ->where('is_active', true)
            ->whereHas('branch', fn ($branch) => $branch->where('is_active', true))
            ->first();

        if (! $integration) {
            throw ValidationException::withMessages([
                'external_branch' => "No active Accounting branch is mapped to {$source} branch {$externalBranchId}.",
            ]);
        }

        return $integration;
    }
}

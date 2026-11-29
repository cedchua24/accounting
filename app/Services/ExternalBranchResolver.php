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
        $integration = ShopBranchIntegration::query()
            ->with('branch')
            ->where('source_key', $sourceKey)
            ->where('external_branch_id', (int) $externalBranchId)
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

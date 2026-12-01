<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShopBranchIntegration;
use App\Services\ExternalBranchResolver;
use Illuminate\Http\Request;

class ShopBranchController extends Controller
{
    public function index()
    {
        return ShopBranchIntegration::query()
            ->with('branch')
            ->where('is_active', true)
            ->whereHas('branch', fn ($branch) => $branch->where('is_active', true))
            ->orderBy('display_name')
            ->get()
            ->map(fn (ShopBranchIntegration $integration) => [
                'id' => $integration->branch_id,
                'integration_id' => $integration->id,
                'code' => $integration->branch->code,
                'name' => $integration->display_name ?: $integration->branch->name,
                'source_key' => $integration->source_key,
                'external_branch_id' => $integration->external_branch_id,
                'is_active' => true,
            ])
            ->values();
    }

    public function show(Request $request, ExternalBranchResolver $branches)
    {
        $integration = $branches->integrationFromHeaders($request);

        if (! $integration) {
            return response()->json([
                'message' => 'X-Accounting-Source and X-External-Branch-Id are required.',
            ], 422);
        }

        return response()->json([
            'accepted' => true,
            'integration_id' => $integration->id,
            'source_key' => trim((string) $request->header('X-Accounting-Source')),
            'display_name' => $integration->display_name,
            'external_branch_id' => $integration->external_branch_id,
            'accounting_branch' => [
                'id' => $integration->branch->id,
                'code' => $integration->branch->code,
                'name' => $integration->branch->name,
            ],
        ]);
    }
}

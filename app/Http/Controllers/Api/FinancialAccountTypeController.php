<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FinancialAccountType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FinancialAccountTypeController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'accounting_type' => ['sometimes', Rule::in(['asset', 'liability'])],
            'direction' => ['sometimes', Rule::in(['incoming', 'outgoing'])],
        ]);

        return FinancialAccountType::query()
            ->when(
                array_key_exists('active', $filters),
                fn ($query) => $query->where('is_active', $request->boolean('active')),
                fn ($query) => $query->where('is_active', true),
            )
            ->when($filters['accounting_type'] ?? null, fn ($query, $type) => $query
                ->where('accounting_type', $type))
            ->when($filters['direction'] ?? null, fn ($query, $direction) => $query
                ->where($direction === 'incoming' ? 'supports_incoming' : 'supports_outgoing', true))
            ->with(['allowedApplications' => fn ($query) => $query
                ->where('is_active', true)
                ->where('is_selectable', true)])
            ->withCount('financialAccounts')
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();
    }
}

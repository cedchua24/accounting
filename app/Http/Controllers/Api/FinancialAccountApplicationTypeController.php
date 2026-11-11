<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FinancialAccountApplicationType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FinancialAccountApplicationTypeController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'selectable' => ['sometimes', 'boolean'],
            'account_type' => ['sometimes', Rule::exists('financial_account_types', 'code')->where('is_active', true)],
            'direction' => ['sometimes', Rule::in(['incoming', 'outgoing', 'both'])],
            'grouped' => ['sometimes', 'boolean'],
        ]);

        $types = FinancialAccountApplicationType::query()
            ->when(
                array_key_exists('active', $filters),
                fn ($query) => $query->where('is_active', $request->boolean('active')),
                fn ($query) => $query->where('is_active', true),
            )
            ->when(
                array_key_exists('selectable', $filters),
                fn ($query) => $query->where('is_selectable', $request->boolean('selectable')),
                fn ($query) => ! array_key_exists('active', $filters) || $request->boolean('active')
                    ? $query->where('is_selectable', true)
                    : $query,
            )
            ->when($filters['account_type'] ?? null, fn ($query, $accountType) => $query
                ->whereHas('compatibleAccountTypes', fn ($types) => $types->where('code', $accountType)))
            ->with('compatibleAccountTypes:id,code,name')
            ->when($filters['direction'] ?? null, function ($query, $direction) {
                if ($direction === 'both') {
                    return $query->where('direction', 'both');
                }

                return $query->whereIn('direction', [$direction, 'both']);
            })
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        if (! $request->boolean('grouped')) {
            return $types;
        }

        return response()->json([
            'incoming' => $types->where('supports_incoming', true)->values(),
            'outgoing' => $types->where('supports_outgoing', true)->values(),
            'bidirectional' => $types->where('direction', 'both')->values(),
            'all' => $types->values(),
        ]);
    }
}

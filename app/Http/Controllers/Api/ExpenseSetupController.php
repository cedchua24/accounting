<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChartAccountGroup;
use App\Models\ExpenseType;
use Illuminate\Http\Request;

class ExpenseSetupController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'include_hidden' => ['nullable', 'boolean'],
            'chart_account_group_id' => ['nullable', 'integer', 'exists:chart_account_groups,id'],
            'expense_type_id' => ['nullable', 'integer', 'exists:expense_types,id'],
            'expense_category_id' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'expense_item_id' => ['nullable', 'integer', 'exists:expense_items,id'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $includeHidden = (bool) ($filters['include_hidden'] ?? false);
        $search = $filters['search'] ?? null;
        $categoryId = $filters['expense_category_id'] ?? null;
        $itemId = $filters['expense_item_id'] ?? null;

        $types = ExpenseType::query()
            ->where('is_active', true)
            ->when($filters['chart_account_group_id'] ?? null, fn ($query, $id) => $query
                ->where('chart_account_group_id', $id))
            ->when($filters['expense_type_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when($categoryId, fn ($query, $id) => $query->whereHas(
                'categories', fn ($categories) => $categories->whereKey($id)->where('is_active', true)
            ))
            ->when($itemId, fn ($query, $id) => $query->whereHas(
                'categories.items', fn ($items) => $items->whereKey($id)
                    ->where('is_active', true)
                    ->when(! $includeHidden, fn ($query) => $query->where('is_hidden', false))
            ))
            ->with('chartAccount', 'chartAccountGroup')
            ->with(['categories' => function ($categories) use ($includeHidden, $search, $categoryId, $itemId) {
                $categories->where('is_active', true)
                    ->when($categoryId, fn ($query, $id) => $query->whereKey($id))
                    ->when($itemId, fn ($query, $id) => $query->whereHas(
                        'items', fn ($items) => $items->whereKey($id)
                            ->where('is_active', true)
                            ->when(! $includeHidden, fn ($query) => $query->where('is_hidden', false))
                    ))
                    ->with('chartAccount')
                    ->with(['items' => function ($items) use ($includeHidden, $search, $itemId) {
                        $items->where('is_active', true)
                            ->when(! $includeHidden, fn ($query) => $query->where('is_hidden', false))
                            ->when($itemId, fn ($query, $id) => $query->whereKey($id))
                            ->when($search, fn ($query, $value) => $query->where(
                                fn ($match) => $match->where('code', 'like', "%{$value}%")
                                    ->orWhere('name', 'like', "%{$value}%")
                                    ->orWhere('details', 'like', "%{$value}%")
                            ))
                            ->with('chartAccount')
                            ->orderBy('display_order')->orderBy('code');
                    }])
                    ->when($search, fn ($query) => $query->where(
                        fn ($match) => $match->where('name', 'like', "%{$search}%")
                            ->orWhereHas('items', fn ($items) => $items
                                ->where('is_active', true)
                                ->when(! $includeHidden, fn ($query) => $query->where('is_hidden', false))
                                ->where(fn ($item) => $item->where('code', 'like', "%{$search}%")
                                    ->orWhere('name', 'like', "%{$search}%")
                                    ->orWhere('details', 'like', "%{$search}%")))
                    ))
                    ->orderBy('display_order')->orderBy('code');
            }])
            ->when($search, fn ($query) => $query->where(
                fn ($match) => $match->where('name', 'like', "%{$search}%")
                    ->orWhereHas('categories', fn ($categories) => $categories
                        ->where('is_active', true)
                        ->where(fn ($category) => $category->where('name', 'like', "%{$search}%")
                            ->orWhereHas('items', fn ($items) => $items
                                ->where('is_active', true)
                                ->when(! $includeHidden, fn ($item) => $item->where('is_hidden', false))
                                ->where(fn ($item) => $item->where('code', 'like', "%{$search}%")
                                    ->orWhere('name', 'like', "%{$search}%")
                                    ->orWhere('details', 'like', "%{$search}%")))))
            ))
            ->orderBy('display_order')->orderBy('code')
            ->get();

        $typeData = $types->map(fn ($type) => [
            ...$type->toArray(),
            'expense_type_code' => $type->code,
            'expense_type' => $type->name,
            'status' => 0,
            'categories' => $type->categories->map(fn ($category) => [
                ...$category->toArray(),
                'expense_category_code' => $category->code,
                'expense_category_name' => $category->name,
                'status' => 0,
                'items' => $category->items->map(fn ($item) => [
                    ...$item->toArray(),
                    'expense_code' => $item->code,
                    'expense_name' => $item->name,
                    'status' => 0,
                ])->values(),
            ])->filter(fn ($category) => ! $search || $category['items']->isNotEmpty()
                || stripos($category['name'], $search) !== false)->values(),
        ])->filter(fn ($type) => ! $categoryId && ! $itemId || $type['categories']->isNotEmpty())->values();

        $groups = ChartAccountGroup::query()
            ->where('is_active', true)
            ->whereIn('id', $typeData->pluck('chart_account_group_id')->filter()->unique())
            ->orderBy('display_order')->orderBy('code')
            ->get()
            ->map(function (ChartAccountGroup $group) use ($typeData) {
                return [
                    ...$group->toArray(),
                    'chart_of_account_code' => $group->code,
                    'chart_of_account_name' => $group->name,
                    'status' => 0,
                    'expense_types' => $typeData
                        ->where('chart_account_group_id', $group->id)
                        ->values(),
                ];
            })->values();

        return response()->json([
            'hierarchy' => $groups,
            'data' => $typeData,
        ]);
    }
}

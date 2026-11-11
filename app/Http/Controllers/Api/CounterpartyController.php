<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCounterpartyRequest;
use App\Models\Counterparty;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CounterpartyController extends Controller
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

    public function store(StoreCounterpartyRequest $request)
    {
        return response()->json(Counterparty::create($request->validated()), 201);
    }

    public function show(Counterparty $counterparty)
    {
        return $counterparty;
    }

    public function update(StoreCounterpartyRequest $request, Counterparty $counterparty)
    {
        $counterparty->update($request->validated());

        return $counterparty->fresh();
    }

    public function destroy(Counterparty $counterparty)
    {
        $counterparty->delete();

        return response()->noContent();
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'type' => ['nullable', Rule::in(['customer', 'supplier'])],
            'active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function query(array $filters)
    {
        return Counterparty::query()
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when(array_key_exists('active', $filters), fn ($query) => $query->where('is_active', $filters['active']))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(
                fn ($match) => $match->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
            ));
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBranchRequest;
use App\Models\Branch;
use Illuminate\Http\Request;

class BranchController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->filters($request);

        return $this->query($filters)->with($this->relations())->orderBy('name')->paginate();
    }

    public function list(Request $request)
    {
        $filters = $this->filters($request);

        return $this->query($filters)->with($this->relations())->orderBy('name')->get();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreBranchRequest $request)
    {
        return response()->json(Branch::create($request->validated())->load($this->relations()), 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Branch $branch)
    {
        return $branch->load($this->relations());
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StoreBranchRequest $request, Branch $branch)
    {
        $branch->update($request->validated());

        return $branch->fresh($this->relations());
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Branch $branch)
    {
        $branch->delete();

        return response()->noContent();
    }

    private function relations(): array
    {
        return ['inventoryAccount', 'dueFromAccount', 'dueToAccount'];
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function query(array $filters)
    {
        return Branch::query()
            ->when(array_key_exists('active', $filters), fn ($query) => $query->where('is_active', $filters['active']))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(
                fn ($match) => $match->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
            ));
    }
}

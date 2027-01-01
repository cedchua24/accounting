<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSalesInvoiceRequest;
use App\Models\SalesInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesInvoiceController extends Controller
{
    public function index(Request $request)
    {
        return SalesInvoice::with('branch', 'customer')
            ->when($request->branch_id, fn ($query, $branch) => $query->where('branch_id', $branch))
            ->when($request->status, fn ($query, $status) => $query->where('status', $status))
            ->latest('invoice_date')->paginate();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreSalesInvoiceRequest $request)
    {
        return response()->json(SalesInvoice::create($request->validated())->load('branch', 'customer'), 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(SalesInvoice $salesInvoice)
    {
        return $salesInvoice->load('branch', 'customer', 'payments.lines.financialAccount', 'payments.lines.paymentMethod', 'refunds.financialAccount', 'refunds.paymentMethod');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StoreSalesInvoiceRequest $request, SalesInvoice $salesInvoice)
    {
        DB::transaction(function () use ($request, $salesInvoice) {
            $invoice = SalesInvoice::lockForUpdate()->findOrFail($salesInvoice->id);
            abort_if($invoice->payments()->where('status', 'posted')->exists() || $invoice->creditApplications()->exists(),
                409, 'An invoice with posted payments or applied credit cannot be edited.');
            $invoice->update($request->validated());
        });

        return $salesInvoice->fresh(['branch', 'customer']);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(SalesInvoice $salesInvoice)
    {
        DB::transaction(function () use ($salesInvoice) {
            $invoice = SalesInvoice::lockForUpdate()->findOrFail($salesInvoice->id);
            abort_if($invoice->payments()->exists() || $invoice->creditApplications()->exists(),
                409, 'An invoice with payments or applied credit cannot be deleted.');
            $invoice->delete();
        });

        return response()->noContent();
    }
}

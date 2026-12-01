<?php

use App\Models\SalesInvoice;
use App\Services\CustomerRefundService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $refunds = app(CustomerRefundService::class);

        SalesInvoice::query()
            ->whereHas('refunds', fn ($query) => $query->where('status', 'posted'))
            ->chunkById(100, function ($invoices) use ($refunds): void {
                foreach ($invoices as $invoice) {
                    $refunds->refreshInvoiceStatus($invoice);
                }
            });
    }

    public function down(): void
    {
        // Statuses are derived from posted payments and refunds; do not restore
        // the former misleading labels when rolling back this data correction.
    }
};

<?php

use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->rewriteCollectionCodes('');
    }

    public function down(): void
    {
        $this->rewriteCollectionCodes('PO');
    }

    private function rewriteCollectionCodes(string $sourcePrefix): void
    {
        DB::table('payments')
            ->leftJoin('sales_invoices', 'sales_invoices.id', '=', 'payments.sales_invoice_id')
            ->where('payments.type', 'customer')
            ->where('payments.direction', 'inflow')
            ->select([
                'payments.id',
                'payments.branch_id',
                'payments.sales_invoice_id',
                'payments.payment_date',
                'payments.created_at',
                'sales_invoices.legacy_id as sales_invoice_legacy_id',
            ])
            ->orderBy('payments.id')
            ->each(function ($payment) use ($sourcePrefix): void {
                $customerOrderId = $payment->sales_invoice_legacy_id ?? $payment->sales_invoice_id;
                $date = str_replace('-', '', substr(
                    (string) ($payment->payment_date ?? $payment->created_at),
                    0,
                    10,
                ));

                DB::table('payments')->where('id', $payment->id)->update([
                    'record_code' => Payment::formatRecordCode(
                        (int) $payment->id,
                        $date,
                        $customerOrderId,
                        $payment->branch_id,
                        'CO',
                        $sourcePrefix,
                    ),
                ]);
            });
    }
};

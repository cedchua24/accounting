<?php

use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->rewriteRecordCodes(true);
    }

    public function down(): void
    {
        $this->rewriteRecordCodes(false);
    }

    private function rewriteRecordCodes(bool $useInternalBranchId): void
    {
        DB::table('payments')
            ->leftJoin('purchase_orders', 'purchase_orders.id', '=', 'payments.purchase_order_id')
            ->leftJoin('sales_invoices', 'sales_invoices.id', '=', 'payments.sales_invoice_id')
            ->select([
                'payments.id',
                'payments.branch_id',
                'payments.type',
                'payments.direction',
                'payments.purchase_order_id',
                'payments.sales_invoice_id',
                'payments.payment_date',
                'payments.created_at',
                'purchase_orders.legacy_id as purchase_order_legacy_id',
                'sales_invoices.legacy_id as sales_invoice_legacy_id',
            ])
            ->orderBy('payments.id')
            ->each(function ($payment) use ($useInternalBranchId): void {
                $isCustomerCollection = $payment->type === 'customer'
                    && $payment->direction === 'inflow';
                $sourceOrderId = $isCustomerCollection
                    ? ($payment->sales_invoice_legacy_id ?? $payment->sales_invoice_id)
                    : ($payment->purchase_order_legacy_id ?? $payment->purchase_order_id);
                $branchId = $payment->branch_id;

                if (! $useInternalBranchId && $branchId !== null) {
                    $branchId = DB::table('shop_branch_integrations')
                        ->where('branch_id', $branchId)
                        ->where('is_active', true)
                        ->value('external_branch_id');
                }

                $date = str_replace('-', '', substr(
                    (string) ($payment->payment_date ?? $payment->created_at),
                    0,
                    10,
                ));

                DB::table('payments')->where('id', $payment->id)->update([
                    'record_code' => Payment::formatRecordCode(
                        (int) $payment->id,
                        $date,
                        $sourceOrderId,
                        $branchId,
                        $isCustomerCollection ? 'CO' : 'PAY',
                        $isCustomerCollection ? '' : 'PO',
                    ),
                ]);
            });
    }
};

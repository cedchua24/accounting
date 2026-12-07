<?php

use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('record_code', 80)->nullable()->unique()->after('number');
        });

        DB::table('payments')
            ->leftJoin('purchase_orders', 'purchase_orders.id', '=', 'payments.purchase_order_id')
            ->select([
                'payments.id',
                'payments.branch_id',
                'payments.purchase_order_id',
                'payments.payment_date',
                'payments.created_at',
                'purchase_orders.legacy_id as purchase_order_legacy_id',
            ])
            ->orderBy('payments.id')
            ->each(function ($payment): void {
                $sourcePurchaseOrderId = $payment->purchase_order_legacy_id
                    ?? $payment->purchase_order_id;
                $date = str_replace('-', '', substr(
                    (string) ($payment->payment_date ?? $payment->created_at),
                    0,
                    10,
                ));

                DB::table('payments')->where('id', $payment->id)->update([
                    'record_code' => Payment::formatRecordCode(
                        (int) $payment->id,
                        $date,
                        $sourcePurchaseOrderId,
                        $payment->branch_id,
                    ),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['record_code']);
            $table->dropColumn('record_code');
        });
    }
};

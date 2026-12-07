<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $cheques = DB::table('cheques')
            ->join('payments', 'payments.id', '=', 'cheques.payment_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'payments.purchase_order_id')
            ->where('cheques.cheque_number', 'like', 'CHK-PAY-%')
            ->whereNotNull('purchase_orders.legacy_id')
            ->select('cheques.id', 'purchase_orders.legacy_id')
            ->orderBy('cheques.id')
            ->get();

        foreach ($cheques as $cheque) {
            DB::table('cheques')
                ->where('id', $cheque->id)
                ->update(['cheque_number' => 'CHQ-'.$cheque->legacy_id]);
        }
    }

    public function down(): void
    {
        // The previous generated ULID cannot be reconstructed safely.
    }
};

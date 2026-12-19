<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE unidentified_receipts MODIFY status ENUM('open','matched','personal','cancelled') NOT NULL DEFAULT 'open'");
            DB::statement("ALTER TABLE unidentified_receipts MODIFY resolution_type ENUM('customer_payment','personal','cancelled') NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('unidentified_receipts')->where('status', 'personal')->update([
                'status' => 'matched',
                'resolution_type' => 'customer_payment',
            ]);
            DB::statement("ALTER TABLE unidentified_receipts MODIFY status ENUM('open','matched','cancelled') NOT NULL DEFAULT 'open'");
            DB::statement("ALTER TABLE unidentified_receipts MODIFY resolution_type ENUM('customer_payment','cancelled') NULL");
        }
    }
};

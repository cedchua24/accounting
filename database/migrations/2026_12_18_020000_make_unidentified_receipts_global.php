<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('unidentified_receipts', 'payment_type')) {
            Schema::table('unidentified_receipts', function (Blueprint $table) {
                $table->enum('payment_type', ['cash', 'e_wallet', 'bank_transfer'])
                    ->nullable()->after('financial_account_id');
            });

            DB::table('unidentified_receipts')
                ->join('financial_accounts', 'financial_accounts.id', '=', 'unidentified_receipts.financial_account_id')
                ->select('unidentified_receipts.id', 'financial_accounts.kind')
                ->orderBy('unidentified_receipts.id')
                ->get()
                ->each(function ($row) {
                    $type = match ($row->kind) {
                        'cash' => 'cash',
                        'e_wallet' => 'e_wallet',
                        default => 'bank_transfer',
                    };
                    DB::table('unidentified_receipts')->where('id', $row->id)->update(['payment_type' => $type]);
                });

            Schema::table('unidentified_receipts', function (Blueprint $table) {
                $table->enum('payment_type', ['cash', 'e_wallet', 'bank_transfer'])
                    ->nullable(false)->change();
            });
        }

        if (Schema::hasColumn('unidentified_receipts', 'branch_id')) {
            Schema::table('unidentified_receipts', function (Blueprint $table) {
                $table->dropConstrainedForeignId('branch_id');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('unidentified_receipts', 'branch_id')) {
            Schema::table('unidentified_receipts', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            });
        }
        if (Schema::hasColumn('unidentified_receipts', 'payment_type')) {
            Schema::table('unidentified_receipts', function (Blueprint $table) {
                $table->dropColumn('payment_type');
            });
        }
    }
};

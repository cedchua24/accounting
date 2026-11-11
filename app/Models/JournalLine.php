<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    use HasFactory;

    protected $fillable = ['transaction_type_id', 'branch_id', 'chart_account_id', 'counterparty_id', 'debit', 'credit', 'description'];

    protected $casts = ['debit' => 'decimal:4', 'credit' => 'decimal:4'];

    protected static function booted(): void
    {
        static::creating(function (JournalLine $line) {
            if (! $line->transaction_type_id) {
                $line->transaction_type_id = app(\App\Services\FinancialTransactionTypeResolver::class)->id($line);
            }
        });
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function chartAccount()
    {
        return $this->belongsTo(ChartAccount::class);
    }

    public function transactionType()
    {
        return $this->belongsTo(TransactionType::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}

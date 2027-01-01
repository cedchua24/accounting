<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerCreditApplication extends Model
{
    protected $fillable = ['journal_entry_id', 'idempotency_key', 'amount'];

    protected $casts = ['amount' => 'decimal:4'];

    protected $hidden = ['idempotency_key'];

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }
}

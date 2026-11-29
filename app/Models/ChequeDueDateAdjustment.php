<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChequeDueDateAdjustment extends Model
{
    protected $fillable = ['cheque_id', 'old_due_date', 'new_due_date', 'reason', 'adjusted_by'];

    protected $casts = ['old_due_date' => 'date', 'new_due_date' => 'date'];

    public function cheque()
    {
        return $this->belongsTo(Cheque::class);
    }

    public function adjustedByUser()
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerPaymentExcessSettlement extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_payment_excess_allocation_id', 'payment_id', 'amount',
    ];

    protected $casts = ['amount' => 'decimal:4'];

    public function allocation()
    {
        return $this->belongsTo(CustomerPaymentExcessAllocation::class, 'customer_payment_excess_allocation_id');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class CustomerPaymentExcessSettlement extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_payment_excess_allocation_id', 'payment_id', 'amount', 'transaction_fee',
        'fee_expense_id', 'fee_payment_id',
        'payout_method', 'recipient_name', 'destination_institution',
        'destination_account_name', 'destination_account_identifier',
    ];

    protected $hidden = ['destination_account_identifier'];

    protected $appends = ['masked_destination_account'];

    protected $casts = ['amount' => 'decimal:4', 'transaction_fee' => 'decimal:4'];

    public function allocation()
    {
        return $this->belongsTo(CustomerPaymentExcessAllocation::class, 'customer_payment_excess_allocation_id');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function feeExpense()
    {
        return $this->belongsTo(Expense::class, 'fee_expense_id');
    }

    public function feePayment()
    {
        return $this->belongsTo(Payment::class, 'fee_payment_id');
    }

    protected function destinationAccountIdentifier(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value ? Crypt::decryptString($value) : null,
            set: function (?string $value) {
                $normalized = preg_replace('/\s+/', '', trim((string) $value));

                return [
                    'destination_account_identifier' => $normalized === '' ? null : Crypt::encryptString($normalized),
                    'destination_account_identifier_last4' => $normalized === '' ? null : substr($normalized, -4),
                ];
            },
        );
    }

    protected function maskedDestinationAccount(): Attribute
    {
        return Attribute::get(fn () => $this->destination_account_identifier_last4
            ? '•••• '.$this->destination_account_identifier_last4
            : null);
    }
}

<?php

namespace App\Http\Requests;

use App\Models\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerPaymentExcessSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'financial_account_id' => ['required', Rule::exists('financial_accounts', 'id')->where('is_active', true)],
            'payment_method_id' => [
                'required',
                Rule::exists('payment_methods', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->where('creates_obligation', false)
                    ->whereIn('type', PaymentMethod::DELIVERY_PROVIDER_PAYOUT_TYPES)),
            ],
            'amount' => ['required', 'numeric', 'gt:0'],
            'transaction_fee' => ['nullable', 'numeric', 'min:0'],
            'payment_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'destination_institution' => ['nullable', 'string', 'max:255'],
            'destination_account_name' => ['nullable', 'string', 'max:255'],
            'destination_account_identifier' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'uuid', 'unique:payments,idempotency_key'],
        ];
    }
}

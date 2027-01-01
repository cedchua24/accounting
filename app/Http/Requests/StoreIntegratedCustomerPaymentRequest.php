<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIntegratedCustomerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'source' => ['required', 'string', 'max:50'],
            'external_branch_id' => ['required', 'integer', 'min:1'],
            'branch_name' => ['required', 'string', 'max:255'],
            'external_customer_id' => ['required', 'integer', 'min:1'],
            'customer_name' => ['required', 'string', 'max:255'],
            'external_order_id' => ['required', 'integer', 'min:1'],
            'order_number' => ['nullable', 'string', 'max:50'],
            'order_date' => ['required', 'date'],
            'order_total' => ['required', 'numeric', 'gt:0'],
            'financial_account_id' => ['required', Rule::exists('financial_accounts', 'id')->where('is_active', true)],
            'payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['required', 'uuid'],
            'excess_allocations' => ['sometimes', 'array', 'max:10'],
            'excess_allocations.*.purpose' => ['required', Rule::in(['delivery_fee', 'refundable_overpayment', 'other', 'customer_credit'])],
            'excess_allocations.*.provider_name' => ['nullable', 'string', 'max:120'],
            'excess_allocations.*.amount' => ['required', 'numeric', 'gt:0'],
            'excess_allocations.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('currency')) {
            $this->merge(['currency' => strtoupper((string) $this->currency)]);
        }
    }
}

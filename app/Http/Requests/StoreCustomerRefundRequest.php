<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $fromCustomerOrder = $this->filled('transaction_id');

        return [
            'branch_id' => [Rule::requiredIf($fromCustomerOrder), 'integer', 'min:1', 'exists:branches,id'],
            'transaction_id' => ['nullable', 'integer', 'min:1'],
            'original_payment_id' => [Rule::requiredIf(! $fromCustomerOrder), 'nullable', 'exists:payments,id'],
            'financial_account_id' => [
                Rule::requiredIf(! $fromCustomerOrder),
                'nullable',
                Rule::exists('financial_accounts', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->where('usable_for_payments', true)
                    ->whereIn('kind', ['cash', 'bank_account', 'checking_account', 'e_wallet'])),
            ],
            'payment_method_id' => [
                Rule::requiredIf(! $fromCustomerOrder),
                'nullable',
                Rule::exists('payment_methods', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->where('creates_obligation', false)
                    ->whereIn('type', ['cash', 'bank_transfer', 'e_wallet'])),
            ],
            'refund_date' => [Rule::requiredIf(! $fromCustomerOrder), 'nullable', 'date'],
            'currency' => [Rule::requiredIf(! $fromCustomerOrder), 'nullable', 'string', 'size:3'],
            'amount' => [Rule::requiredIf(! $fromCustomerOrder), 'nullable', 'numeric', 'gt:0'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'payout_method' => ['nullable', Rule::in(['cash', 'e_wallet', 'bank_transfer'])],
            'destination_institution' => ['nullable', 'string', 'max:255'],
            'destination_account_name' => ['nullable', 'string', 'max:255'],
            'destination_account_identifier' => ['nullable', 'string', 'max:255'],
            'transaction_fee' => ['nullable', 'numeric', 'min:0'],
            'payout_reference' => ['nullable', 'string', 'max:100'],
            'reference' => ['nullable', 'string', 'max:100'],
            'reason' => [Rule::requiredIf(! $fromCustomerOrder), 'nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'uuid'],
            'post' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'idempotency_key' => $this->input('idempotency_key', $this->header('Idempotency-Key')),
        ]);

        if ($this->has('currency')) {
            $this->merge(['currency' => strtoupper((string) $this->currency)]);
        }
    }
}

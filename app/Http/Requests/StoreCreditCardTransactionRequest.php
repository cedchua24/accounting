<?php

namespace App\Http\Requests;

use App\Models\FinancialAccount;
use Illuminate\Foundation\Http\FormRequest;

class StoreCreditCardTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['prohibited'],
            'offset_account_id' => ['prohibited'],
            'payment_method_id' => ['prohibited'],
            'counterparty_id' => ['prohibited'],
            'payment_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:payment_date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'installment_count' => ['sometimes', 'integer', 'between:1,60'],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'uuid', 'unique:payments,idempotency_key'],
        ];
    }

    public function after(): array
    {
        return [function ($validator) {
            /** @var FinancialAccount|null $card */
            $card = $this->route('financialAccount');

            if (! $card instanceof FinancialAccount || $card->kind !== 'credit_card') {
                return;
            }

            if (! $card->is_active) {
                $validator->errors()->add('credit_card', 'This credit card is inactive.');
            }
            if (! $card->default_debit_account_id) {
                $validator->errors()->add('credit_card', 'This credit card does not have a dedicated debit ledger. Update the card setup before posting transactions.');
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('payment_date') && $this->has('transaction_date')) {
            $this->merge(['payment_date' => $this->input('transaction_date')]);
        }
    }
}

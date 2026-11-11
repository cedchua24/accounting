<?php

namespace App\Http\Requests;

use App\Models\FinancialAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreChequeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('is_active', true)],
            'direction' => ['prohibited'],
            'cheque_number' => ['required', 'string', 'max:100'],
            'financial_account_id' => ['nullable', 'exists:financial_accounts,id'],
            'counterparty_id' => ['nullable', 'exists:counterparties,id'],
            'payment_id' => ['nullable', 'exists:payments,id'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'payment_date' => ['nullable', 'date', 'after_or_equal:issue_date', 'required_if:status,paid'],
            'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'status' => ['sometimes', Rule::in(['pending', 'deposited', 'paid', 'bounced', 'cancelled'])],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function after(): array
    {
        return [function ($validator) {
            $account = FinancialAccount::find($this->financial_account_id);

            if (! $account) {
                $validator->errors()->add('financial_account_id', 'A cheque requires a checking account.');
            } elseif ($account->kind !== 'checking_account') {
                $validator->errors()->add('financial_account_id', 'A cheque must use a checking account.');
            }

            if ($account && strtoupper((string) $this->currency) !== $account->currency) {
                $validator->errors()->add('currency', 'The cheque currency must match the financial account.');
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('currency')) {
            $this->merge(['currency' => strtoupper((string) $this->currency)]);
        }
    }
}

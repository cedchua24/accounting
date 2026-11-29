<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCreditCardTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:payment_date'],
            'memo' => ['nullable', 'string'],
            'amount' => ['prohibited'],
            'installment_count' => ['prohibited'],
            'reference' => ['prohibited'],
            'credit_card_id' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Models\FinancialAccountApplication;
use App\Models\FinancialAccountType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFinancialAccountRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $allowedApplicationIds = FinancialAccountType::query()
            ->where('code', $this->input('kind'))
            ->first()?->allowedApplications()
            ->where('is_active', true)
            ->where('is_selectable', true)
            ->pluck('financial_account_application_types.id')
            ->all() ?? [];

        return [
            'owner_branch_id' => ['nullable', Rule::exists('branches', 'id')->where('is_active', true)],
            'is_company_wide' => ['required', 'boolean'],
            'branch_ids' => ['sometimes', 'array', 'distinct'],
            'branch_ids.*' => ['required', Rule::exists('branches', 'id')->where('is_active', true)],
            'financial_institution_id' => [Rule::requiredIf($this->kind !== 'cash'), 'nullable', 'exists:financial_institutions,id'],
            'chart_account_id' => [
                'sometimes',
                'integer',
                'exists:chart_accounts,id',
                Rule::unique('financial_accounts', 'chart_account_id'),
            ],
            'kind' => [
                'required',
                Rule::exists('financial_account_types', 'code')->where('is_active', true),
            ],
            'name' => [Rule::requiredIf(! $this->filled('account_holder')), 'nullable', 'string', 'max:255'],
            'account_number' => [Rule::requiredIf($this->kind !== 'cash'), 'nullable', 'string', 'max:100'],
            'account_holder' => ['nullable', 'integer', Rule::exists('user_accounts', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'credit_limit' => [Rule::requiredIf($this->kind === 'credit_card'), 'nullable', 'numeric', 'gte:0'],
            'statement_day' => [Rule::requiredIf($this->kind === 'credit_card'), 'nullable', 'integer', 'between:1,31'],
            'due_day' => [Rule::requiredIf($this->kind === 'credit_card'), 'nullable', 'integer', 'between:1,31'],
            'buffer_days' => ['sometimes', 'integer', 'between:0,365'],
            'usable_for_receipts' => ['sometimes', 'boolean'],
            'usable_for_payments' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'application_ids' => ['sometimes', 'array', 'distinct'],
            'application_ids.*' => [
                'required',
                'integer',
                Rule::in($allowedApplicationIds),
            ],
        ];
    }

    public function after(): array
    {
        return [function ($validator) {
            $branchIds = collect($this->input('branch_ids', []))->map(fn ($id) => (int) $id);
            if ($this->boolean('is_company_wide') && $branchIds->isNotEmpty()) {
                $validator->errors()->add('branch_ids', 'A company-wide account does not need individual branch access.');
            }
            if (! $this->boolean('is_company_wide') && $branchIds->isEmpty()) {
                $validator->errors()->add('branch_ids', 'Select at least one branch for a restricted account.');
            }
            if ($this->owner_branch_id && ! $this->boolean('is_company_wide') && ! $branchIds->contains((int) $this->owner_branch_id)) {
                $validator->errors()->add('owner_branch_id', 'The managing branch must also have access to the account.');
            }

            if ($this->filled('chart_account_id')) {
                $ledger = \App\Models\ChartAccount::find($this->integer('chart_account_id'));
                $expectedType = $this->kind === 'credit_card' ? 'liability' : 'asset';
                $isFreshTemporaryLedger = $ledger
                    && str_starts_with($ledger->code, 'FA-')
                    && $ledger->type === $expectedType
                    && ! $ledger->financialAccount()->exists()
                    && ! \App\Models\JournalLine::where('chart_account_id', $ledger->id)->exists();
                if (! $isFreshTemporaryLedger) {
                    $validator->errors()->add(
                        'chart_account_id',
                        'Only a fresh unassigned temporary FA-* ledger may be linked during creation.'
                    );
                }
            }

            if (! $this->filled('account_number')) {
                return;
            }
            $hash = hash('sha256', strtoupper((string) preg_replace('/\s+/', '', trim($this->account_number))));
            $duplicate = \App\Models\FinancialAccount::where('account_number_hash', $hash)
                ->when($this->route('financial_account'), fn ($query, $account) => $query->whereKeyNot($account->id))
                ->exists();
            if ($duplicate) {
                $validator->errors()->add('account_number', 'This account number already exists.');
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('currency')) {
            $this->merge(['currency' => strtoupper((string) $this->currency)]);
        }
        if (! $this->filled('name') && $this->filled('account_holder')) {
            $this->merge([
                'name' => \App\Models\FinancialAccount::normalizeAccountName(null, null, $this->input('kind')),
            ]);
        }
        $applications = $this->input('application_ids', $this->input('applications'));
        if (is_array($applications)) {
            $this->merge([
                'application_ids' => array_map(
                    [FinancialAccountApplication::class, 'normalizeId'],
                    $applications
                ),
            ]);
        }
    }
}

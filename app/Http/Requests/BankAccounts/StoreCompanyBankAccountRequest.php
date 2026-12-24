<?php

namespace App\Http\Requests\BankAccounts;

use App\Support\Normalize;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit one of our bank accounts: bank, branch, account name and a unique account number
 * are required; notes are optional. held_by: empty for the company's own account, else the name of
 * the person whose account it is.
 */
class StoreCompanyBankAccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['bank_name', 'branch', 'account_name', 'held_by', 'notes'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Normalize::name($this->input($field)) ?: null]);
            }
        }
        if (is_string($this->input('account_number'))) {
            $this->merge(['account_number' => preg_replace('/\s+/', '', $this->input('account_number')) ?: null]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'bank_name' => ['required', 'string', 'max:150'],
            'branch' => ['required', 'string', 'max:150'],
            'account_name' => ['required', 'string', 'max:150'],
            'account_number' => [
                'required', 'string', 'max:30', 'regex:/^[0-9A-Za-z-]+$/',
                Rule::unique('company_bank_accounts', 'account_number')->ignore($this->route('bank_account')),
            ],
            'held_by' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'bank_name.required' => 'Enter the bank name.',
            'branch.required' => 'Enter the branch name.',
            'account_name.required' => 'Enter the account name.',
            'account_number.required' => 'Enter the account number.',
            'account_number.regex' => 'Use only digits, letters and dashes.',
            'account_number.unique' => 'This account number is already in the list.',
        ];
    }
}

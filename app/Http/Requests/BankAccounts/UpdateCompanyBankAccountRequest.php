<?php

namespace App\Http\Requests\BankAccounts;

/**
 * Same rules as adding, all optional (PATCH), plus is_active.
 */
class UpdateCompanyBankAccountRequest extends StoreCompanyBankAccountRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...array_map(fn (array $rules) => ['sometimes', ...$rules], parent::rules()),
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}

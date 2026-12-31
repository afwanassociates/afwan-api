<?php

namespace App\Http\Requests\Accounts\Concerns;

use App\Enums\PaymentMethod;
use Illuminate\Validation\Rule;

/**
 * Our bank account on a bank payment (the money left from it) or a bank receipt (the money came
 * into it), user 2026-12-14: required for a bank entry, one of the active accounts (when
 * editing, the entry's current account stays valid).
 */
trait ValidatesCompanyBankAccount
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function companyBankAccountRules(?int $currentId): array
    {
        return [
            'company_bank_account_id' => [
                'nullable',
                'required_if:payment_method,'.PaymentMethod::Bank->value,
                'integer',
                Rule::exists('company_bank_accounts', 'id')->where(fn ($q) => $q->where('is_active', true)
                    ->when($currentId, fn ($q, $id) => $q->orWhere('id', $id))),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function companyBankAccountMessages(string $which): array
    {
        return [
            'company_bank_account_id.required_if' => "Choose our bank account the money {$which}.",
            'company_bank_account_id.exists' => 'Choose an active bank account of ours.',
        ];
    }
}

<?php

namespace App\Http\Requests\Accounts;

use App\Enums\CashHandover;
use App\Enums\CashPaymentType;
use App\Enums\PayeeType;
use App\Enums\PaymentMethod;
use App\Http\Requests\Accounts\Concerns\ValidatesCompanyBankAccount;
use App\Http\Requests\Accounts\Concerns\ValidatesMobileBanking;
use App\Models\CashPayment;
use App\Models\PassportEntry;
use App\Support\ExpenseTypeRule;
use App\Support\Normalize;
use App\Support\PassportMoney;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Record or edit a cash payment (the whole form is sent both times).
 * "Paid to" (payee_type) is a party, an owner or another payee. A party or
 * owner must be active (when editing, the payment's current party stays
 * valid); another payee is typed with the expense category, the purpose
 * and optionally their bill / receipt number.
 */
class StoreCashPaymentRequest extends FormRequest
{
    use ValidatesCompanyBankAccount, ValidatesMobileBanking;

    protected function prepareForValidation(): void
    {
        foreach (['payee_name', 'purpose', 'bill_no', 'bank_name', 'bank_branch', 'bank_account_name', 'deposit_slip_no', 'mobile_trx_id', 'received_by_name', 'note'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Normalize::name($this->input($field)) ?: null]);
            }
        }
        if (is_string($this->input('bank_account_number'))) {
            $this->merge(['bank_account_number' => preg_replace('/\s+/', '', $this->input('bank_account_number')) ?: null]);
        }
        $this->normalizeMobileNumber();
        // Who took the cash (user, 2026-12-15): "+880 1712-345678" → "01712345678".
        if (is_string($this->input('received_by_mobile'))) {
            $digits = preg_replace('/\D+/', '', $this->input('received_by_mobile'));
            $this->merge(['received_by_mobile' => preg_replace('/^880?(?=1)/', '0', $digits) ?: null]);
        }
        if (is_string($this->input('received_by_nid_passport'))) {
            $this->merge(['received_by_nid_passport' => Normalize::passportNumber($this->input('received_by_nid_passport')) ?: null]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $payee = PayeeType::tryFrom((string) $this->input('payee_type'));
        $currentPartyId = $this->payment()?->party_id;
        $isOther = $payee === PayeeType::Other;
        $isAgent = $payee === PayeeType::Agent;
        $currentAgentId = $this->payment()?->recruitment_agent_id;
        $isMalaysiaAgent = $payee === PayeeType::MalaysiaAgent;
        $currentMalaysiaAgentId = $this->payment()?->malaysia_agent_id;
        // How a cash payment was given (user, 2026-12-24): handed over unless chosen.
        $handover = $this->input('payment_method') === PaymentMethod::Cash->value
            ? CashHandover::tryFrom((string) $this->input('cash_handover')) ?? CashHandover::Handed
            : null;
        $needsBank = $this->input('payment_method') === PaymentMethod::Bank->value || $handover === CashHandover::BankDeposit;
        $bankRequired = $needsBank ? 'required' : 'nullable';
        $allowedTypes = $payee ? array_map(fn (CashPaymentType $t) => $t->value, $payee->paymentTypes()) : CashPaymentType::values();

        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'payee_type' => ['required', Rule::in(PayeeType::values())],
            'party_id' => $isOther || $isAgent || $isMalaysiaAgent ? ['nullable'] : [
                'required',
                'integer',
                Rule::exists('parties', 'id')->where(function ($query) use ($payee, $currentPartyId) {
                    $query->where('type', $payee?->partyType()?->value)
                        ->where(fn ($q) => $q->where('is_active', true)->when($currentPartyId, fn ($q, $id) => $q->orWhere('id', $id)));
                }),
            ],
            // A partner agent (never the Own agent: the company does not pay itself) that is
            // active (when editing, the payment's current agent stays valid).
            'recruitment_agent_id' => $isAgent ? [
                'required',
                'integer',
                Rule::exists('recruitment_agents', 'id')->where(fn ($q) => $q->where('is_own', false)
                    ->where(fn ($q) => $q->where('is_active', true)
                        ->when($currentAgentId, fn ($q, $id) => $q->orWhere('id', $id)))),
            ] : ['nullable'],
            // An active Malaysia agent (when editing, the payment's current agent stays valid).
            'malaysia_agent_id' => $isMalaysiaAgent ? [
                'required',
                'integer',
                Rule::exists('malaysia_agents', 'id')->where(fn ($q) => $q->where('is_active', true)
                    ->when($currentMalaysiaAgentId, fn ($q, $id) => $q->orWhere('id', $id))),
            ] : ['nullable'],
            'payee_name' => $isOther ? ['required', 'string', 'max:150'] : ['nullable'],
            'payment_type' => [
                'required',
                Rule::in($allowedTypes),
            ],
            'purpose' => [$isOther ? 'required' : 'nullable', 'string', 'max:150'],
            'expense_category' => $isOther ? ['required', ExpenseTypeRule::activeOr($this->payment()?->expense_category?->value)] : ['nullable'],
            'bill_no' => ['nullable', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StorePartyRequest::MAX_AMOUNT],
            'payment_method' => ['required', Rule::in(PaymentMethod::values())],
            'cash_handover' => ['nullable', Rule::in(CashHandover::values())],
            'bank_name' => [$bankRequired, 'string', 'max:150'],
            'bank_branch' => [$bankRequired, 'string', 'max:150'],
            'bank_account_name' => [$bankRequired, 'string', 'max:150'],
            'bank_account_number' => [$bankRequired, 'string', 'max:30', 'regex:/^[0-9A-Za-z-]+$/'],
            'deposit_slip_no' => ['nullable', 'string', 'max:50'],
            ...$this->companyBankAccountRules($this->payment()?->company_bank_account_id),
            ...$this->mobileBankingRules($handover === CashHandover::MobileSend),
            'mobile_trx_id' => ['nullable', 'string', 'max:50'],
            // Cash in hand: who took the cash (user, 2026-12-15): who received it, or who deposited
            // it into their bank or sent it by mobile banking (user, 2026-12-24).
            'received_by_name' => [$handover !== null ? 'required' : 'nullable', 'string', 'max:150'],
            'received_by_mobile' => ['nullable', 'string', 'regex:/^01[3-9]\d{8}$/'],
            'received_by_nid_passport' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:500'],
            // A refund to a party may name the passports it pays back (user, 2026-12-10).
            'refund_passports' => ['nullable', 'array', 'max:200'],
            'refund_passports.*.passport_entry_id' => ['required', 'integer', 'distinct'],
            'refund_passports.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StorePartyRequest::MAX_AMOUNT],
        ];
    }

    /**
     * Refund passports: only on a refund to a party, no more than the payment, each the party's
     * and paid more than it costs (a returned passport's money over its return charge), none
     * cleared.
     *
     * @return list<\Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $lines = $this->input('refund_passports');
            if ($validator->errors()->isNotEmpty() || ! is_array($lines) || $lines === []) {
                return;
            }
            if ($this->input('payee_type') !== PayeeType::Client->value || $this->input('payment_type') !== CashPaymentType::Refund->value) {
                $validator->errors()->add('refund_passports', 'Only a refund to a party pays back passports.');

                return;
            }
            $total = array_sum(array_map(fn (array $l) => (float) $l['amount'], $lines));
            if ($total - (float) $this->input('amount') > 0.004) {
                $validator->errors()->add('refund_passports', 'The passports\' refunds (৳'.number_format($total, 2).') are more than the amount paid.');
            }
            $ids = array_map(fn (array $l) => (int) $l['passport_entry_id'], $lines);
            $passports = PassportEntry::query()->whereIn('id', $ids)->get(['id', 'entry_no', 'reference_id', 'clearance_id'])->keyBy('id');
            $balances = PassportMoney::balances($ids, exceptPaymentId: $this->payment()?->id);
            foreach ($lines as $index => $line) {
                $passport = $passports->get((int) $line['passport_entry_id']);
                $extra = $passport ? -($balances[$passport->id] ?? 0) : 0;
                $message = match (true) {
                    $passport === null => 'A chosen passport no longer exists.',
                    $passport->reference_id !== (int) $this->input('party_id') => "Passport #{$passport->entry_no} is not this party's.",
                    $passport->clearance_id !== null => "Passport #{$passport->entry_no} is cleared: nothing is refunded for it.",
                    $extra <= 0.004 => "Passport #{$passport->entry_no} has nothing to refund.",
                    (float) $line['amount'] - $extra > 0.004 => "Passport #{$passport->entry_no}: at most ৳".number_format($extra, 2).' to refund.',
                    default => null,
                };
                if ($message !== null) {
                    $validator->errors()->add("refund_passports.{$index}.amount", $message);
                }
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $payee = PayeeType::tryFrom((string) $this->input('payee_type'));
        $allowed = $payee
            ? implode(' or ', array_map(fn (CashPaymentType $t) => strtolower($t->label()), $payee->paymentTypes()))
            : '';

        return [
            'date.required' => 'Choose the date.',
            'payee_type.required' => 'Choose who the money is paid to.',
            'party_id.required' => 'Choose who the money is paid to.',
            'recruitment_agent_id.required' => 'Choose the recruitment agent.',
            'recruitment_agent_id.exists' => 'Choose an active partner recruitment agent (the Own agent is never paid).',
            'malaysia_agent_id.required' => 'Choose the Malaysia agent.',
            'malaysia_agent_id.exists' => 'Choose an active Malaysia agent.',
            'party_id.exists' => 'Choose an active '.($payee === PayeeType::Owner ? 'owner' : 'party').'.',
            'payee_name.required' => 'Enter the name of who you paid.',
            'expense_category.required' => 'Choose what the money was spent on.',
            'expense_category.exists' => 'Choose an active expense type.',
            'payment_type.required' => 'Choose what the payment is for.',
            'payment_type.in' => $allowed !== ''
                ? 'A payment to this payee can only be '.(preg_match('/^[aeiou]/', $allowed) ? 'an' : 'a')." {$allowed}."
                : 'Choose what the payment is for.',
            'purpose.required' => 'Enter the purpose (e.g. office rent).',
            'amount.required' => 'Enter the amount.',
            'amount.gt' => 'The amount must be more than 0.',
            'cash_handover.in' => 'Choose how the cash was given.',
            'bank_name.required' => 'Enter the bank name.',
            'bank_branch.required' => 'Enter the branch name.',
            'bank_account_name.required' => 'Enter the bank account name.',
            'bank_account_number.required' => 'Enter the bank account number.',
            'bank_account_number.regex' => 'Use only digits, letters and dashes.',
            'received_by_name.required' => match (CashHandover::tryFrom((string) $this->input('cash_handover'))) {
                CashHandover::BankDeposit => 'Enter the name of who deposited the cash.',
                CashHandover::MobileSend => 'Enter the name of who sent the money.',
                default => 'Enter the name of who received the cash.',
            },
            'received_by_mobile.regex' => 'Enter an 11-digit mobile number (01XXXXXXXXX).',
            ...$this->companyBankAccountMessages('was paid from'),
            ...$this->mobileBankingMessages(),
        ];
    }

    protected function moneyVerb(): string
    {
        return 'paid';
    }

    /**
     * The payment being edited, or null when creating.
     */
    public function payment(): ?CashPayment
    {
        return $this->route('cash_payment');
    }
}

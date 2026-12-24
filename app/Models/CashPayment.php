<?php

namespace App\Models;

use App\Casts\AsExpenseCategory;
use App\Enums\CashHandover;
use App\Enums\CashPaymentType;
use App\Enums\MobileBankingProvider;
use App\Enums\PayeeType;
use App\Enums\PaymentMethod;
use App\Models\Concerns\HasApproval;
use App\Models\Concerns\HasEditRequests;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Money paid to a party, an owner or another payee. A party/owner payee's
 * details come from the party record; another payee is typed (payee_name,
 * purpose). Write through App\Services\CashPaymentService, which keeps the
 * ledger line in step and the cash in hand from going negative.
 */
#[Fillable(['date', 'payee_type', 'party_id', 'recruitment_agent_id', 'malaysia_agent_id', 'payee_name', 'payment_type', 'expense_category', 'purpose', 'bill_no', 'amount', 'payment_method', 'cash_handover', 'company_bank_account_id', 'bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number', 'deposit_slip_no', 'mobile_provider', 'mobile_number', 'mobile_trx_id', 'received_by_name', 'received_by_mobile', 'received_by_nid_passport', 'note'])]
class CashPayment extends Model
{
    use HasApproval, HasEditRequests;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'year' => 'integer',
            'sequence' => 'integer',
            'payee_type' => PayeeType::class,
            'payment_type' => CashPaymentType::class,
            'amount' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'mobile_provider' => MobileBankingProvider::class,
            'cash_handover' => CashHandover::class,
            'expense_category' => AsExpenseCategory::class,
        ];
    }

    /**
     * The payee's name: the party's, or the typed one.
     */
    public function payeeName(): string
    {
        return $this->party?->name ?? (string) $this->payee_name;
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * The recruitment agent paid (payee_type agent).
     *
     * @return BelongsTo<RecruitmentAgent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(RecruitmentAgent::class, 'recruitment_agent_id');
    }

    /**
     * The Malaysia agent paid (payee_type malaysia_agent).
     *
     * @return BelongsTo<MalaysiaAgent, $this>
     */
    public function malaysiaAgent(): BelongsTo
    {
        return $this->belongsTo(MalaysiaAgent::class);
    }

    /**
     * @return HasOne<PartyTransaction, $this>
     */
    public function ledgerLine(): HasOne
    {
        return $this->hasOne(PartyTransaction::class);
    }

    /**
     * What the payment was for, in one line: "Payment to owner", or for an
     * expense "Office rent · October rent · Bill no. 123".
     */
    public function summary(): string
    {
        return implode(' · ', array_filter([
            $this->expense_category?->label() ?? $this->payment_type->label(),
            $this->purpose,
            $this->bill_no ? 'Bill no. '.$this->bill_no : null,
        ]));
    }

    /**
     * Money the owner returned on this owner loan (loan return receipts).
     *
     * @return HasMany<CashReceipt, $this>
     */
    public function loanReturns(): HasMany
    {
        return $this->hasMany(CashReceipt::class, 'owner_loan_id');
    }

    /**
     * Company bills the owner paid with this owner loan.
     *
     * @return HasMany<OwnerLoanBill, $this>
     */
    public function loanBills(): HasMany
    {
        return $this->hasMany(OwnerLoanBill::class, 'owner_loan_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The returned passports a refund pays back, with how much each (user, 2026-12-10).
     *
     * @return HasMany<CashPaymentPassport, $this>
     */
    public function refundPassports(): HasMany
    {
        return $this->hasMany(CashPaymentPassport::class);
    }

    /**
     * Our bank account the money left from (a payment) or came into (a receipt).
     *
     * @return BelongsTo<CompanyBankAccount, $this>
     */
    public function companyBankAccount(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class);
    }
}

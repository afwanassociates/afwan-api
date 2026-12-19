<?php

namespace App\Models;

use App\Enums\BusinessType;
use App\Enums\CashReceiptType;
use App\Enums\MobileBankingProvider;
use App\Enums\PaymentMethod;
use App\Models\Concerns\HasApproval;
use App\Models\Concerns\HasEditRequests;
use Database\Factories\CashReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Money received from a party or an owner. The payer's name, mobile and
 * address come from the party record. A party's recruitment cash may name
 * what it pays for: per company an amount and the passports (lines). Create, edit and delete through
 * App\Services\CashReceiptService, which keeps the ledger line in step.
 */
#[Fillable(['date', 'party_id', 'receipt_type', 'owner_loan_id', 'business_type', 'country_code', 'amount', 'payment_method', 'company_bank_account_id', 'bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number', 'mobile_provider', 'mobile_number', 'note'])]
class CashReceipt extends Model
{
    /** @use HasFactory<CashReceiptFactory> */
    use HasApproval, HasEditRequests, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'year' => 'integer',
            'sequence' => 'integer',
            'receipt_type' => CashReceiptType::class,
            'business_type' => BusinessType::class,
            'amount' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'mobile_provider' => MobileBankingProvider::class,
            'cancelled_lines' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * The destination country of a recruitment receipt.
     *
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }

    /**
     * What a party's receipt pays for, one line per company.
     *
     * @return HasMany<CashReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(CashReceiptLine::class)->orderBy('id');
    }

    /**
     * The party-ledger line this receipt wrote.
     *
     * @return HasOne<PartyTransaction, $this>
     */
    public function ledgerLine(): HasOne
    {
        return $this->hasOne(PartyTransaction::class);
    }

    /**
     * The owner loan (a cash payment) a loan return settles.
     *
     * @return BelongsTo<CashPayment, $this>
     */
    public function ownerLoan(): BelongsTo
    {
        return $this->belongsTo(CashPayment::class, 'owner_loan_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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

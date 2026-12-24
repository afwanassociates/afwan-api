<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\BusinessType;
use App\Enums\CashReceiptType;
use App\Enums\PartyType;
use App\Enums\PaymentMethod;
use App\Http\Requests\Accounts\StoreCashReceiptRequest;
use App\Models\CashReceipt;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\PassportPricing;
use App\Support\YearlyNumber;
use Illuminate\Validation\ValidationException;

/**
 * Every cash receipt write goes through here, so the receipt and the line it
 * writes in the party ledger always agree. A new or edited receipt is pending
 * until approved (App\Services\ApprovalService); only approved ones count.
 */
class CashReceiptService
{
    public function __construct(private readonly CashBook $cashBook, private readonly OwnerLoans $ownerLoans) {}

    /**
     * Record a receipt with the next number of its year (CR-2026-0001).
     *
     * @param  array<string, mixed>  $data  validated StoreCashReceiptRequest data
     */
    public function create(array $data, User $user): CashReceipt
    {
        $this->checkDate($data);

        return $this->cashBook->guarded(function () use ($data, $user) {
            $receipt = new CashReceipt($this->attributes($data));
            $this->checkLoanReturn($receipt);
            $receipt->receipt_no = YearlyNumber::assign($receipt, $data['date'], 'CR');
            $receipt->created_by = $user->id;
            $receipt->updated_by = $user->id;
            $receipt->status = ApprovalStatus::Pending;
            $receipt->save();

            $this->syncLedgerLine($receipt, $user);
            $this->syncLines($receipt, $data['companies'] ?? []);

            return $receipt;
        }, asIfApproved: true);
    }

    /**
     * Edit a pending or returned receipt; it becomes pending again. Its number
     * never changes, even if the date moves to another year.
     * An approved edit (App\Services\EntryEdits) passes $status Approved: the entry keeps counting.
     *
     * @param  array<string, mixed>  $data  validated StoreCashReceiptRequest data
     */
    public function update(CashReceipt $receipt, array $data, User $user, ApprovalStatus $status = ApprovalStatus::Pending): CashReceipt
    {
        $this->checkDate($data);

        return $this->cashBook->guarded(function () use ($receipt, $data, $user, $status) {
            $receipt->fill($this->attributes($data));
            // The form names no passports (user, 2026-12-19): an older receipt keeps the ones it
            // has while its party, country and amount stay; else the money is the reference's.
            $keepsLines = ! array_key_exists('companies', $data) && ! $receipt->isDirty(['party_id', 'business_type', 'country_code', 'amount']);
            $this->checkLoanReturn($receipt);
            $receipt->updated_by = $user->id;
            $receipt->status = $status;
            $receipt->save();

            $this->syncLedgerLine($receipt, $user);
            if (! $keepsLines) {
                $this->syncLines($receipt, $data['companies'] ?? []);
            }

            return $receipt;
        }, asIfApproved: true);
    }

    /**
     * Delete a receipt that is not approved (it never counted); its ledger
     * line goes with it (cascade).
     */
    public function delete(CashReceipt $receipt): void
    {
        $receipt->delete();
    }

    /**
     * An owner's loan return may not exceed what is outstanding on the loan it names.
     */
    private function checkLoanReturn(CashReceipt $receipt): void
    {
        if ($receipt->receipt_type === CashReceiptType::LoanReturn) {
            $this->ownerLoans->assertSettleable($receipt->owner_loan_id, $receipt->party_id, (float) $receipt->amount, $receipt->id);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function checkDate(array $data): void
    {
        // Only money received as cash goes into cash in hand.
        if ($data['payment_method'] === PaymentMethod::Cash->value) {
            $this->cashBook->assertOnOrAfterOpening($data['date']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function attributes(array $data): array
    {
        $isBank = $data['payment_method'] === PaymentMethod::Bank->value;
        $isMobile = $data['payment_method'] === PaymentMethod::MobileBanking->value;
        // Business and country are for a party's money only; the country for recruitment only.
        $isClient = $data['party_type'] === PartyType::Client->value;
        $business = $isClient ? $data['business_type'] : null;

        return [
            'date' => $data['date'],
            'party_id' => $data['party_id'],
            'receipt_type' => $data['receipt_type'],
            // A loan return names the owner loan it settles.
            'owner_loan_id' => $data['receipt_type'] === CashReceiptType::LoanReturn->value ? $data['owner_loan_id'] : null,
            'business_type' => $business,
            'country_code' => $business === BusinessType::Recruitment->value ? $data['country_code'] : null,
            'amount' => $data['amount'],
            'payment_method' => $data['payment_method'],
            // Bank details only mean something for a bank deposit: our account the money came
            // into, and the sender's bank (user, 2026-12-14).
            'company_bank_account_id' => $isBank ? ($data['company_bank_account_id'] ?? null) : null,
            'bank_name' => $isBank ? $data['bank_name'] : null,
            'bank_branch' => $isBank ? $data['bank_branch'] : null,
            'bank_account_name' => $isBank ? $data['bank_account_name'] : null,
            'bank_account_number' => $isBank ? $data['bank_account_number'] : null,
            // Likewise the provider and wallet number for mobile banking.
            'mobile_provider' => $isMobile ? $data['mobile_provider'] : null,
            'mobile_number' => $isMobile ? $data['mobile_number'] : null,
            'note' => $data['note'] ?? null,
        ];
    }

    /**
     * Replace what the receipt pays for: per company the amount, full or part
     * payment, and the passports (checked by StoreCashReceiptRequest). The
     * passports are locked first, so two receipts saved at once cannot both
     * pay off the same passport.
     *
     * @param  list<array{company_id: int, amount: numeric-string|float|int, is_full_payment: bool, passport_ids: list<int>}>  $companies
     */
    private function syncLines(CashReceipt $receipt, array $companies): void
    {
        $receipt->lines()->delete();
        if ($companies === []) {
            return;
        }

        $ids = array_merge(...array_map(fn (array $company) => array_map('intval', $company['passport_ids']), $companies));
        PassportEntry::withTrashed()->whereIn('id', $ids)->lockForUpdate()->pluck('id');
        $paidOff = StoreCashReceiptRequest::paidOffElsewhere($ids, $receipt->id);
        // What each passport still owes, before this receipt: its share is capped at it.
        $dues = PassportPricing::dues($ids, $receipt->id);

        foreach ($companies as $index => $company) {
            $passportIds = array_map('intval', $company['passport_ids']);
            $taken = array_values(array_filter($passportIds, fn (int $id) => $paidOff->has($id)));
            if ($taken !== []) {
                throw ValidationException::withMessages([
                    "companies.{$index}.passport_ids" => 'A chosen passport was just paid off on '.$paidOff->get($taken[0]).'. Reload and try again.',
                ]);
            }

            $line = $receipt->lines()->create([
                'company_id' => $company['company_id'],
                'amount' => $company['amount'],
                'is_full_payment' => (bool) $company['is_full_payment'],
            ]);
            // The line's amount over its passports in order (none over what is left on it).
            $shares = PassportPricing::fill((float) $company['amount'], array_intersect_key($dues, array_flip($passportIds)));
            $line->passports()->attach(array_combine($passportIds, array_map(
                fn (int $id) => ['cash_receipt_id' => $receipt->id, 'amount' => $shares[$id] ?? 0],
                $passportIds,
            )));
        }
    }

    /**
     * Write (or rewrite) the receipt's party-ledger line.
     */
    private function syncLedgerLine(CashReceipt $receipt, User $user): void
    {
        /** @var Party $party */
        $party = Party::query()->findOrFail($receipt->party_id);
        /** @var CashReceiptType $type */
        $type = $receipt->receipt_type;

        $line = $receipt->ledgerLine()->firstOrNew();
        $line->party_id = $party->id;
        $line->status = $receipt->status;
        $line->fill([
            'date' => $receipt->date,
            'type' => $type->ledgerType($party->type),
            'amount' => $receipt->amount,
            'note' => $receipt->note,
        ]);
        $line->created_by ??= $user->id;
        $line->save();
    }
}

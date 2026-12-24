<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\CashHandover;
use App\Enums\CashPaymentType;
use App\Enums\PayeeType;
use App\Enums\PaymentMethod;
use App\Models\CashPayment;
use App\Models\MalaysiaAgent;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use App\Support\PassportMoney;
use App\Support\YearlyNumber;
use Illuminate\Validation\ValidationException;

/**
 * Every cash payment write goes through here: the payment, the line it
 * writes in a party/owner ledger (none for other payees), and the cash book
 * check that cash in hand never goes negative. A new or edited payment is
 * pending until approved (App\Services\ApprovalService).
 */
class CashPaymentService
{
    public function __construct(private readonly CashBook $cashBook) {}

    /**
     * Record a payment with the next number of its year (CP-2026-0001).
     *
     * @param  array<string, mixed>  $data  validated StoreCashPaymentRequest data
     */
    public function create(array $data, User $user): CashPayment
    {
        $this->checkDate($data);

        return $this->cashBook->guarded(function () use ($data, $user) {
            $payment = new CashPayment($this->attributes($data));
            $payment->payment_no = YearlyNumber::assign($payment, $data['date'], 'CP');
            $payment->created_by = $user->id;
            $payment->updated_by = $user->id;
            $payment->status = ApprovalStatus::Pending;
            $payment->save();

            $this->syncLedgerLine($payment, $user);
            $this->syncRefundPassports($payment, $data);

            return $payment;
        }, asIfApproved: true);
    }

    /**
     * Edit a pending or returned payment; it becomes pending again. Its number never changes.
     * An approved edit (App\Services\EntryEdits) passes $status Approved: the entry keeps counting.
     *
     * @param  array<string, mixed>  $data  validated StoreCashPaymentRequest data
     */
    public function update(CashPayment $payment, array $data, User $user, ApprovalStatus $status = ApprovalStatus::Pending): CashPayment
    {
        $this->checkDate($data);

        return $this->cashBook->guarded(function () use ($payment, $data, $user, $status) {
            $payment->fill($this->attributes($data));
            $payment->updated_by = $user->id;
            $payment->status = $status;
            $payment->save();

            $this->syncLedgerLine($payment, $user);
            $this->syncRefundPassports($payment, $data);

            return $payment;
        }, asIfApproved: true);
    }

    /**
     * Delete a payment that is not approved (it never counted); its ledger
     * line goes with it (cascade).
     */
    public function delete(CashPayment $payment): void
    {
        $payment->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function checkDate(array $data): void
    {
        // Only money paid as cash comes out of cash in hand.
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
        $isCash = $data['payment_method'] === PaymentMethod::Cash->value;
        // A cash payment handed over, deposited into their bank or sent by mobile banking
        // (user, 2026-12-24): only our cash goes down; the bank or wallet fields name theirs.
        $handover = $isCash ? CashHandover::tryFrom((string) ($data['cash_handover'] ?? '')) ?? CashHandover::Handed : null;
        $isDeposit = $handover === CashHandover::BankDeposit;
        $isSend = $handover === CashHandover::MobileSend;
        $isHanded = $handover === CashHandover::Handed;
        $isOther = $data['payee_type'] === PayeeType::Other->value;
        $isAgent = $data['payee_type'] === PayeeType::Agent->value;
        // An agent payment keeps the agent's name as it was (cash book, approvals).
        $agent = $isAgent ? RecruitmentAgent::query()->findOrFail($data['recruitment_agent_id']) : null;
        $isMalaysiaAgent = $data['payee_type'] === PayeeType::MalaysiaAgent->value;
        $malaysiaAgent = $isMalaysiaAgent ? MalaysiaAgent::query()->findOrFail($data['malaysia_agent_id']) : null;
        // A party / owner payment keeps the party's standard name too (user, 2026-12-14).
        $party = $isOther || $isAgent || $isMalaysiaAgent ? null : Party::query()->find($data['party_id']);

        return [
            'date' => $data['date'],
            'payee_type' => $data['payee_type'],
            // A party/owner payee is the party record; another payee is typed.
            'party_id' => $isOther || $isAgent || $isMalaysiaAgent ? null : $data['party_id'],
            'recruitment_agent_id' => $agent?->id,
            'malaysia_agent_id' => $malaysiaAgent?->id,
            // The payee's standard name, "Name (CODE)", as it was then; typed for another payee.
            'payee_name' => $isOther ? $data['payee_name'] : ($agent ?? $malaysiaAgent ?? $party)?->label(),
            'payment_type' => $data['payment_type'],
            // Category and bill number describe an expense (another payee) only.
            'expense_category' => $isOther ? $data['expense_category'] : null,
            'purpose' => $data['purpose'] ?? null,
            'bill_no' => $isOther ? ($data['bill_no'] ?? null) : null,
            'amount' => $data['amount'],
            'payment_method' => $data['payment_method'],
            'cash_handover' => $handover,
            // Our account the money left from, and the receiver's bank (user, 2026-12-14).
            'company_bank_account_id' => $isBank ? ($data['company_bank_account_id'] ?? null) : null,
            'bank_name' => $isBank || $isDeposit ? $data['bank_name'] : null,
            'bank_branch' => $isBank || $isDeposit ? $data['bank_branch'] : null,
            'bank_account_name' => $isBank || $isDeposit ? $data['bank_account_name'] : null,
            'bank_account_number' => $isBank || $isDeposit ? $data['bank_account_number'] : null,
            'deposit_slip_no' => $isDeposit ? ($data['deposit_slip_no'] ?? null) : null,
            'mobile_provider' => $isMobile || $isSend ? $data['mobile_provider'] : null,
            'mobile_number' => $isMobile || $isSend ? $data['mobile_number'] : null,
            'mobile_trx_id' => $isSend ? ($data['mobile_trx_id'] ?? null) : null,
            'received_by_name' => $isHanded ? ($data['received_by_name'] ?? null) : null,
            'received_by_mobile' => $isHanded ? ($data['received_by_mobile'] ?? null) : null,
            'received_by_nid_passport' => $isHanded ? ($data['received_by_nid_passport'] ?? null) : null,
            'note' => $data['note'] ?? null,
        ];
    }

    /**
     * The returned passports a refund pays back (checked by StoreCashPaymentRequest); the
     * passports are locked first so two refunds never pay back the same money.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncRefundPassports(CashPayment $payment, array $data): void
    {
        $lines = $payment->payment_type === CashPaymentType::Refund && $payment->party_id !== null
            ? ($data['refund_passports'] ?? [])
            : [];
        $payment->refundPassports()->delete();
        if ($lines === []) {
            return;
        }
        $ids = array_map(fn (array $l) => (int) $l['passport_entry_id'], $lines);
        PassportEntry::withTrashed()->whereIn('id', $ids)->lockForUpdate()->pluck('id');
        $balances = PassportMoney::balances($ids, exceptPaymentId: $payment->id);
        foreach ($lines as $index => $line) {
            $id = (int) $line['passport_entry_id'];
            if ((float) $line['amount'] + ($balances[$id] ?? 0) > 0.004) {
                throw ValidationException::withMessages(["refund_passports.{$index}.amount" => 'This passport was just refunded elsewhere. Reload and try again.']);
            }
            $payment->refundPassports()->create(['passport_entry_id' => $id, 'amount' => $line['amount']]);
        }
    }

    /**
     * Write, rewrite or remove the payment's party-ledger line.
     */
    private function syncLedgerLine(CashPayment $payment, User $user): void
    {
        /** @var CashPaymentType $type */
        $type = $payment->payment_type;
        $ledgerType = $type->ledgerType();

        if ($payment->party_id === null || $ledgerType === null) {
            $payment->ledgerLine()->delete();

            return;
        }

        $line = $payment->ledgerLine()->firstOrNew();
        $line->party_id = $payment->party_id;
        $line->status = $payment->status;
        $line->fill([
            'date' => $payment->date,
            'type' => $ledgerType,
            'amount' => $payment->amount,
            'note' => $payment->purpose ?? $payment->note,
        ]);
        $line->created_by ??= $user->id;
        $line->save();
    }
}

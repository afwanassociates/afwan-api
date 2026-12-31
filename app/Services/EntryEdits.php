<?php

namespace App\Services;

use App\Casts\ExpenseCategoryValue;
use App\Enums\ApprovalStatus;
use App\Enums\CashPaymentType;
use App\Enums\EditRequestStatus;
use App\Enums\UserRole;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\CashTransfer;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\Country;
use App\Models\EntryEditRequest;
use App\Models\MalaysiaAgent;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Correcting an approved cash receipt, payment or transfer (user, 2026-12-06):
 *
 * 1. someone in the accounts team asks, with a reason (Requested);
 * 2. the super admin allows it (Granted) or declines it;
 * 3. the team saves the corrected entry: it is kept here as a draft (Submitted), checked as if
 *    it were saved, and the approved entry keeps counting as it is;
 * 4. the super admin approves the draft, which then replaces the entry (still approved), or
 *    sends it back to be fixed (Granted again), or declines it.
 *
 * Cancelling an approved entry (user, 2026-12-09) is a request of kind "cancel": the team asks
 * with a reason, the super admin approves (the entry is cancelled: kept on record, out of the
 * books) or declines it.
 *
 * Every approved request keeps what changed (applied_changes) and the entry as it was
 * (snapshot), for the entry's history. One open request (edit or cancel) per entry at a time.
 */
class EntryEdits
{
    public function __construct(
        private readonly CashReceiptService $receipts,
        private readonly CashPaymentService $payments,
        private readonly CashTransferService $transfers,
        private readonly OwnerLoans $ownerLoans,
        private readonly CashBook $cashBook,
    ) {}

    /**
     * Ask to edit (kind "edit") or cancel (kind "cancel") an approved entry.
     */
    public function request(CashReceipt|CashPayment|CashTransfer $entry, string $reason, User $user, string $kind = EntryEditRequest::KIND_EDIT): EntryEditRequest
    {
        $cancel = $kind === EntryEditRequest::KIND_CANCEL;
        if (! $user->hasRole(...UserRole::accountsTeam())) {
            throw new AuthorizationException($cancel ? 'Only the accounts team asks to cancel an entry.' : 'Only the accounts team asks to edit an entry.');
        }

        return DB::transaction(function () use ($entry, $reason, $user, $kind, $cancel) {
            $entry = $entry->newQuery()->lockForUpdate()->findOrFail($entry->getKey());
            if (! $entry->isApproved()) {
                throw ValidationException::withMessages(['reason' => $cancel
                    ? 'Only an approved entry is cancelled this way. Delete this one directly.'
                    : 'Only an approved entry needs an edit request. Edit this one directly.']);
            }
            if ($entry->openEditRequest()->exists()) {
                throw ValidationException::withMessages(['reason' => 'This entry already has an open edit or cancel request.']);
            }
            // A receipt or refund behind a cleared passport stays as it is.
            Clearances::assertEntryFree($entry, 'reason');

            return $entry->editRequests()->create([
                'kind' => $kind,
                'status' => EditRequestStatus::Requested,
                'reason' => $reason,
                'requested_by' => $user->id,
                'requested_at' => now(),
            ]);
        });
    }

    public function grant(EntryEditRequest $request, User $user): EntryEditRequest
    {
        $this->assertKind($request, EntryEditRequest::KIND_EDIT);

        return $this->decide($request, $user, [EditRequestStatus::Requested], function (EntryEditRequest $request) use ($user) {
            $request->status = EditRequestStatus::Granted;
            $request->granted_by = $user->id;
            $request->granted_at = now();
        });
    }

    /** Close the request with nothing changed (at any open step). */
    public function decline(EntryEditRequest $request, User $user, string $reason): EntryEditRequest
    {
        return $this->decide($request, $user, [EditRequestStatus::Requested, EditRequestStatus::Granted, EditRequestStatus::Submitted],
            function (EntryEditRequest $request) use ($user, $reason) {
                $request->status = EditRequestStatus::Declined;
                $request->decline_reason = $reason;
                $request->decided_by = $user->id;
                $request->decided_at = now();
            });
    }

    /** Send the draft back to be fixed: the edit stays allowed. */
    public function sendBack(EntryEditRequest $request, User $user, string $reason): EntryEditRequest
    {
        $this->assertKind($request, EntryEditRequest::KIND_EDIT);

        return $this->decide($request, $user, [EditRequestStatus::Submitted], function (EntryEditRequest $request) use ($reason) {
            $request->status = EditRequestStatus::Granted;
            $request->return_reason = $reason;
        });
    }

    /**
     * Save the corrected entry as the request's draft. It is checked as if it were saved
     * (cash in hand, passports, loans), so a draft that could never be approved is refused now.
     *
     * @param  array<string, mixed>  $data  the entry's validated Store…Request data
     */
    public function submit(CashReceipt|CashPayment|CashTransfer $entry, array $data, User $user): EntryEditRequest
    {
        if (! $user->hasRole(...UserRole::accountsTeam())) {
            throw new AuthorizationException('Only the accounts team edits entries.');
        }

        DB::beginTransaction();
        try {
            /** @var EntryEditRequest|null $request */
            $request = $entry->editRequests()->whereIn('status', EditRequestStatus::open())
                ->lockForUpdate()->latest('id')->first();
            if ($request?->status !== EditRequestStatus::Granted || $request->isCancel()) {
                throw ValidationException::withMessages(['status' => $request?->status === EditRequestStatus::Submitted
                    ? 'This edit is already waiting for approval.'
                    : 'The super admin has not allowed an edit of this entry.']);
            }
            $entry = $entry->newQuery()->lockForUpdate()->findOrFail($entry->getKey());
            if (! $entry->isApproved()) {
                throw ValidationException::withMessages(['status' => 'This entry is no longer approved. Reload the page.']);
            }

            // A dry run: applied, checked, and rolled back.
            $this->apply($entry, $data, $user);
        } finally {
            DB::rollBack();
        }

        return DB::transaction(function () use ($request, $data, $user) {
            $request = EntryEditRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== EditRequestStatus::Granted) {
                throw ValidationException::withMessages(['status' => 'This edit request changed meanwhile. Reload the page.']);
            }
            $request->status = EditRequestStatus::Submitted;
            $request->changes = $data;
            $request->submitted_by = $user->id;
            $request->submitted_at = now();
            $request->return_reason = null;
            $request->save();

            return $request;
        });
    }

    /** Apply the draft: it replaces the entry, which stays approved (by the super admin). */
    public function approve(EntryEditRequest $request, User $user): EntryEditRequest
    {
        $this->assertSuperAdmin($user);
        if ($request->isCancel()) {
            return $this->cancel($request, $user);
        }

        return DB::transaction(function () use ($request, $user) {
            $request = EntryEditRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== EditRequestStatus::Submitted) {
                throw ValidationException::withMessages(['status' => 'This edit is no longer waiting for approval. Reload the page.']);
            }
            /** @var CashReceipt|CashPayment|CashTransfer $entry */
            $entry = $request->entry()->getQuery()->lockForUpdate()->firstOrFail();
            if (! $entry->isApproved()) {
                throw ValidationException::withMessages(['status' => 'This entry is no longer approved, so the edit cannot be applied. Decline it.']);
            }
            Clearances::assertEntryFree($entry);

            // Kept for the entry's history: what changed, and the entry as it was.
            $request->applied_changes = $this->differences($entry, $request->changes ?? []);
            $request->snapshot = $this->snapshot($entry);

            /** @var User $submitter */
            $submitter = User::query()->findOrFail($request->submitted_by);
            $entry = $this->apply($entry, $request->changes ?? [], $submitter);
            $entry->approved_by = $user->id;
            $entry->approved_at = now();
            $entry->save();

            $request->status = EditRequestStatus::Approved;
            $request->decided_by = $user->id;
            $request->decided_at = now();
            $request->save();

            return $request;
        });
    }

    /**
     * Approve a cancel request: the entry is cancelled. It stays on record (status cancelled,
     * who and why) but leaves the books: cash, bank and mobile balances, the cash book, the
     * party ledger and the Payment Report. A receipt's companies and passports move to
     * cancelled_lines, so the passports it paid are due again. Refused when the cash was
     * already spent (a day would go negative) or an owner loan has returns or bills.
     */
    private function cancel(EntryEditRequest $request, User $user): EntryEditRequest
    {
        return $this->cashBook->guarded(function () use ($request, $user) {
            $request = EntryEditRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== EditRequestStatus::Requested) {
                throw ValidationException::withMessages(['status' => 'This cancel request is no longer waiting. Reload the page.']);
            }
            /** @var CashReceipt|CashPayment|CashTransfer $entry */
            $entry = $request->entry()->getQuery()->lockForUpdate()->firstOrFail();
            if (! $entry->isApproved()) {
                throw ValidationException::withMessages(['status' => 'This entry is no longer approved, so it cannot be cancelled. Decline the request.']);
            }
            Clearances::assertEntryFree($entry);
            if ($entry instanceof CashPayment) {
                try {
                    $this->ownerLoans->assertNoSettlements($entry);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['status' => collect($e->errors())->flatten()->first()]);
                }
            }

            $request->snapshot = $this->snapshot($entry);

            if ($entry instanceof CashReceipt) {
                $entry->cancelled_lines = $request->snapshot['companies'] ?? [];
                // The passports it paid are due again (the lines' passports go with them).
                $entry->lines()->delete();
            }
            $entry->status = ApprovalStatus::Cancelled;
            $entry->cancelled_by = $user->id;
            $entry->cancelled_at = now();
            $entry->cancel_reason = $request->reason;
            $entry->save();
            if ($entry instanceof CashReceipt || $entry instanceof CashPayment) {
                $entry->ledgerLine()->update(['status' => ApprovalStatus::Cancelled->value]);
            }

            $request->status = EditRequestStatus::Approved;
            $request->decided_by = $user->id;
            $request->decided_at = now();
            $request->save();

            return $request;
        }, 'status');
    }

    /**
     * The entry as it is, in words, for its history: every field, and a receipt's companies.
     *
     * @return array<string, mixed>
     */
    public function snapshot(CashReceipt|CashPayment|CashTransfer $entry): array
    {
        $skip = ['id', 'year', 'sequence', 'status', 'created_by', 'updated_by', 'approved_by', 'approved_at',
            'returned_by', 'returned_at', 'return_reason', 'cancelled_by', 'cancelled_at', 'cancel_reason',
            'cancelled_lines', 'created_at', 'updated_at'];
        $fields = [];
        foreach (array_keys($entry->getAttributes()) as $key) {
            if (in_array($key, $skip, true)) {
                continue;
            }
            $value = $this->display($entry, $key);
            if ($value !== '—') {
                $fields[] = ['field' => $this->label($key), 'value' => $value];
            }
        }

        $companies = $entry instanceof CashReceipt
            ? $entry->lines()->with(['company' => fn ($q) => $q->withTrashed()->select('id', 'name'), 'passports' => fn ($q) => $q->withTrashed()])->get()
                ->map(fn ($line) => [
                    'company_id' => $line->company_id,
                    'company_name' => $line->company?->name,
                    'amount' => (float) $line->amount,
                    'is_full_payment' => (bool) $line->is_full_payment,
                    'passports' => $line->passports->map(fn ($p) => [
                        'id' => $p->id,
                        'entry_no' => $p->entry_no,
                        'passport_name' => $p->passport_name,
                        'passport_number' => $p->passport_number,
                        'amount' => $p->pivot->amount !== null ? (float) $p->pivot->amount : null,
                    ])->values()->all(),
                ])->values()->all()
            : [];

        return ['fields' => $fields, 'companies' => $companies];
    }

    /**
     * What the draft changes, field by field, in words: [{field, from, to}].
     *
     * @return list<array{field: string, from: string, to: string}>
     */
    public function differences(CashReceipt|CashPayment|CashTransfer $entry, array $changes): array
    {
        $draft = clone $entry;
        $draft->forceFill($this->attributes($entry, $changes));

        $rows = [];
        foreach (array_keys($this->attributes($entry, $changes)) as $key) {
            if (! array_key_exists($key, $entry->getAttributes())) {
                continue;
            }
            // A party payment's payee name follows the party (shown as the party's change).
            if ($key === 'payee_name' && $entry instanceof CashPayment && $entry->party_id !== null && $draft->party_id === $entry->party_id) {
                continue;
            }
            $from = $this->display($entry, $key);
            $to = $this->display($draft, $key);
            if ($from !== $to) {
                $rows[] = ['field' => $this->label($key), 'from' => $from, 'to' => $to];
            }
        }

        // The form names no passports (user, 2026-12-19): an older receipt keeps the ones it has while
        // its party, country and amount stay (CashReceiptService::update), so nothing to show.
        $keepsLines = $entry instanceof CashReceipt && ! array_key_exists('companies', $changes)
            && ! collect(['party_id', 'business_type', 'country_code', 'amount'])->contains(fn (string $f) => $this->display($entry, $f) !== $this->display($draft, $f));
        if ($entry instanceof CashReceipt && ! $keepsLines) {
            $from = $this->linesText($entry->lines()->with(['company:id,name', 'passports:id,entry_no'])->get()
                ->map(fn ($line) => [$line->company?->name, (float) $line->amount, $line->is_full_payment, $line->passports->pluck('entry_no')->all()])
                ->all());
            $companies = $changes['companies'] ?? [];
            $names = Company::withTrashed()->whereIn('id', array_column($companies, 'company_id'))->pluck('name', 'id');
            $numbers = PassportEntry::withTrashed()->whereIn('id', array_merge([], ...array_map(fn ($c) => (array) $c['passport_ids'], $companies)))->pluck('entry_no', 'id');
            $to = $this->linesText(array_map(fn ($c) => [
                $names[$c['company_id']] ?? null,
                (float) $c['amount'],
                (bool) $c['is_full_payment'],
                array_map(fn ($id) => $numbers[(int) $id] ?? null, (array) $c['passport_ids']),
            ], $companies));
            if ($from !== $to) {
                $rows[] = ['field' => 'Companies & passports', 'from' => $from, 'to' => $to];
            }
        }

        return $rows;
    }

    /**
     * @param  list<EditRequestStatus>  $from
     */
    private function decide(EntryEditRequest $request, User $user, array $from, callable $change): EntryEditRequest
    {
        $this->assertSuperAdmin($user);

        return DB::transaction(function () use ($request, $from, $change) {
            $request = EntryEditRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! in_array($request->status, $from, true)) {
                throw ValidationException::withMessages(['status' => 'This edit request changed meanwhile. Reload the page.']);
            }
            $change($request);
            $request->save();

            return $request;
        });
    }

    private function assertKind(EntryEditRequest $request, string $kind): void
    {
        if ($request->kind !== $kind) {
            throw ValidationException::withMessages(['status' => $request->isCancel()
                ? 'This is a cancel request: approve or decline it.'
                : 'This is an edit request.']);
        }
    }

    private function assertSuperAdmin(User $user): void
    {
        if ($user->role !== UserRole::SuperAdmin) {
            throw new AuthorizationException('Only the super admin decides edit requests.');
        }
    }

    /**
     * Rewrite the entry with the draft, as approved. Owner loans that already have returns
     * or bills keep their amount, owner and type.
     *
     * @param  array<string, mixed>  $data
     */
    private function apply(CashReceipt|CashPayment|CashTransfer $entry, array $data, User $user): CashReceipt|CashPayment|CashTransfer
    {
        if ($entry instanceof CashPayment && $entry->payment_type === CashPaymentType::OwnerLoan) {
            $new = $this->payments->attributes($data);
            $changed = (float) $new['amount'] !== (float) $entry->amount
                || (string) $new['party_id'] !== (string) $entry->party_id
                || $new['payment_type'] !== $entry->payment_type->value;
            if ($changed) {
                $this->ownerLoans->assertNoSettlements($entry);
            }
        }

        try {
            return match (true) {
                $entry instanceof CashReceipt => $this->receipts->update($entry, $data, $user, ApprovalStatus::Approved),
                $entry instanceof CashPayment => $this->payments->update($entry, $data, $user, ApprovalStatus::Approved),
                $entry instanceof CashTransfer => $this->transfers->update($entry, $data, $user, ApprovalStatus::Approved),
            };
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['status' => 'The edit could not be applied. Reload the page and try again.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(CashReceipt|CashPayment|CashTransfer $entry, array $data): array
    {
        return match (true) {
            $entry instanceof CashReceipt => $this->receipts->attributes($data),
            $entry instanceof CashPayment => $this->payments->attributes($data),
            $entry instanceof CashTransfer => CashTransferService::attributes($data),
        };
    }

    private function display(Model $model, string $key): string
    {
        $value = $model->getAttribute($key);
        if ($value === null || $value === '') {
            return '—';
        }

        return match (true) {
            $key === 'party_id' => ($party = Party::query()->find($value)) ? "{$party->name} ({$party->code})" : '—',
            $key === 'recruitment_agent_id' => RecruitmentAgent::query()->find($value)?->label() ?? '—',
            $key === 'malaysia_agent_id' => MalaysiaAgent::query()->find($value)?->label() ?? '—',
            $key === 'company_bank_account_id' => CompanyBankAccount::query()->find($value)?->label() ?? '—',
            $key === 'owner_loan_id' => CashPayment::query()->find($value)?->payment_no ?? '—',
            $key === 'country_code' => Country::query()->where('code', $value)->value('name') ?? (string) $value,
            $key === 'amount' => number_format((float) $value, 2),
            $value instanceof ExpenseCategoryValue => $value->label(),
            $value instanceof BackedEnum => method_exists($value, 'label') ? $value->label() : (string) $value->value,
            $value instanceof CarbonInterface => $value->format('d-m-Y'),
            is_bool($value) => $value ? 'Yes' : 'No',
            default => (string) $value,
        };
    }

    private function label(string $key): string
    {
        return match ($key) {
            'country_code' => 'Country',
            'payment_method' => 'Paid by',
            'company_bank_account_id' => 'Our bank account',
            'channel' => 'Bank or mobile banking',
            'received_by_nid_passport' => 'Received by NID / Passport',
            'cash_handover' => 'Cash given',
            'deposit_slip_no' => 'Deposit slip no.',
            'mobile_trx_id' => 'Transaction ID',
            default => ucfirst(str_replace('_', ' ', preg_replace('/_id$/', '', $key))),
        };
    }

    /**
     * @param  list<array{0: ?string, 1: float, 2: bool, 3: list<?string>}>  $lines
     */
    private function linesText(array $lines): string
    {
        if ($lines === []) {
            return '—';
        }

        return implode('; ', array_map(fn (array $line) => ($line[0] ?? '?').': '.number_format($line[1], 2)
            .($line[2] ? ' (full)' : ' (part)')
            .($line[3] === [] ? '' : ' · #'.implode(', #', $line[3])), $lines));
    }
}

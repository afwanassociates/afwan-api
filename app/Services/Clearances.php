<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\CashTransfer;
use App\Models\Clearance;
use App\Models\ClearancePassport;
use App\Models\Party;
use App\Models\PassportActivity;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\PassportMoney;
use App\Support\ReferenceMoney;
use App\Support\YearlyNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Party clearance (user, 2026-12-10): a party's passports declared fully settled, for the
 * clearance letter. Each one is done (Visa done or later) or returned, with nothing waiting
 * for approval and nothing left to pay or refund (App\Services\PartySettlement). One that
 * still owes may be paid off in the same clearance by moving money from the party's other
 * passports (a payment move approved with the clearance).
 *
 * Pending until approved (the usual routing: the staff's to the accounts head, the head's to
 * the super admin), checked again then. Once approved its passports are cleared: their price,
 * money and moves are locked (rate saves skip them, receipts and refunds paying them cannot be
 * edited or cancelled) until the super admin cancels the clearance.
 */
class Clearances
{
    public function __construct(private readonly PartySettlement $settlement, private readonly PaymentMoves $moves) {}

    /**
     * @param  array{date: string, note?: string|null, passport_ids: list<int|string>, moves?: list<array{passport_entry_id: int|string, amount: float|int|string}>}  $data
     */
    public function create(Party $party, array $data, User $user): Clearance
    {
        return DB::transaction(function () use ($party, $data, $user) {
            $ids = array_values(array_unique(array_map('intval', $data['passport_ids'])));
            $lines = array_values(array_filter($data['moves'] ?? [], fn (array $l) => abs((float) $l['amount']) >= 0.005));
            $this->moves->lockPassports([...$ids, ...array_map(fn (array $l) => (int) $l['passport_entry_id'], $lines)]);
            $rows = $this->assertClearable($party, $ids, $lines, null, null, 'passport_ids');

            $clearance = new Clearance([
                'party_id' => $party->id,
                'date' => $data['date'],
                'amount' => round($rows->sum(fn (array $r) => (float) $r['cost']), 2),
                'note' => $data['note'] ?? null,
            ]);
            $clearance->clearance_no = YearlyNumber::assign($clearance, $data['date'], 'CL');
            $clearance->created_by = $user->id;
            $clearance->updated_by = $user->id;
            $clearance->status = ApprovalStatus::Pending;
            $clearance->save();
            $this->writePassports($clearance, $rows, $this->movedIn($lines));

            if ($lines !== []) {
                $this->moves->create($party, ['date' => $data['date'], 'note' => 'For clearance '.$clearance->clearance_no, 'lines' => $lines], $user, $clearance->id);
            }

            return $clearance;
        });
    }

    /**
     * The passports can be cleared, once $lines (+ in, - out) have moved: each is not blocked,
     * and owes nothing after the move. Returns their rows.
     *
     * @param  list<int>  $ids
     * @param  list<array{passport_entry_id: int|string, amount: float|int|string}>  $lines
     * @return Collection<int, array<string, mixed>>
     */
    private function assertClearable(Party $party, array $ids, array $lines, ?int $clearanceId, ?int $moveId, string $field): Collection
    {
        if ($ids === []) {
            throw ValidationException::withMessages([$field => 'Tick the passports to clear.']);
        }
        if ($lines !== []) {
            $this->moves->check($party, $lines, $moveId, $clearanceId, $field);
        }
        $moved = $this->movedIn($lines);
        $rows = $this->settlement->passports($party, $ids, $moveId, exceptClearanceId: $clearanceId);
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if ($row === null) {
                throw ValidationException::withMessages([$field => 'A chosen passport is not this party\'s (or was deleted).']);
            }
            if ($row['clear_state'] === 'blocked') {
                throw ValidationException::withMessages([$field => "Passport #{$row['entry_no']}: {$row['clear_blocked']}"]);
            }
            $left = round((float) $row['balance'] - ($moved[$id] ?? 0), 2);
            if (abs($left) > 0.004) {
                throw ValidationException::withMessages([$field => $left > 0
                    ? "Passport #{$row['entry_no']} still owes ৳".number_format($left, 2).': move money in or receive it first.'
                    : "Passport #{$row['entry_no']} would have ৳".number_format(-$left, 2).' more than it costs.']);
            }
        }

        return $rows->only($ids);
    }

    /**
     * @param  list<array{passport_entry_id: int|string, amount: float|int|string}>  $lines
     * @return array<int, float> passport id => + in / - out
     */
    private function movedIn(array $lines): array
    {
        $moved = [];
        foreach ($lines as $line) {
            $moved[(int) $line['passport_entry_id']] = round((float) $line['amount'], 2);
        }

        return $moved;
    }

    /**
     * The clearance's passports with their money once settled (paid = cost).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, float>  $moved
     */
    private function writePassports(Clearance $clearance, Collection $rows, array $moved): void
    {
        $clearance->passports()->delete();
        foreach ($rows as $row) {
            $clearance->passports()->create([
                'passport_entry_id' => $row['id'],
                'kind' => $row['is_returned'] ? ClearancePassport::RETURNED : ClearancePassport::DONE,
                'stage_label' => $row['stage_label'],
                'price' => (float) $row['cost'],
                'paid' => round($row['paid'] + ($moved[$row['id']] ?? 0) + $row['refunded'], 2),
                'refunded' => $row['refunded'],
            ]);
        }
    }

    /** Before approving: everything still holds (with its own move counted). */
    public function assertApprovable(Clearance $clearance): void
    {
        $move = $clearance->move()->first();
        $ids = $clearance->passports()->pluck('passport_entry_id')->map(fn ($id) => (int) $id)->all();
        $lines = $move ? $this->moves->linesOf($move) : [];
        $this->moves->lockPassports([...$ids, ...array_column($lines, 'passport_entry_id')]);
        $this->assertClearable($clearance->party, $ids, $lines, $clearance->id, $move?->id, 'status');
    }

    /**
     * After approving: its move counts, its passports are cleared, the letter's figures are
     * refreshed and each passport's history says so.
     */
    public function approved(Clearance $clearance, User $user): void
    {
        $move = $clearance->move()->first();
        $lines = $move ? $this->moves->linesOf($move) : [];
        $ids = $clearance->passports()->pluck('passport_entry_id')->map(fn ($id) => (int) $id)->all();
        // Figures before the move counts (it is added below), then the move.
        $rows = $this->settlement->passports($clearance->party, $ids, $move?->id, exceptClearanceId: $clearance->id);
        $this->writePassports($clearance, $rows, $this->movedIn($lines));
        if ($move !== null) {
            $move->forceFill(['status' => ApprovalStatus::Approved, 'approved_by' => $user->id, 'approved_at' => now()])->save();
            $this->moves->logApproved($move, $user);
        }
        PassportEntry::withTrashed()->whereIn('id', $ids)->toBase()->update(['clearance_id' => $clearance->id]);
        foreach ($ids as $id) {
            PassportActivity::record($id, 'accounts', 'settled', 'Cleared (party clearance)', [
                ['label' => 'Clearance', 'value' => $clearance->clearance_no],
                ['label' => 'Party', 'value' => $clearance->party->name],
            ], $user);
        }
    }

    /** Returned to the preparer: its move goes back with it. */
    public function sentBack(Clearance $clearance, User $user): void
    {
        $clearance->move()->update([
            'status' => ApprovalStatus::Rejected->value,
            'returned_by' => $user->id,
            'returned_at' => now(),
            'return_reason' => $clearance->return_reason,
        ]);
    }

    /**
     * Cancel an approved clearance (the super admin): kept on record, its passports are no
     * longer cleared and its move stops counting.
     */
    public function cancel(Clearance $clearance, User $user, string $reason): Clearance
    {
        return DB::transaction(function () use ($clearance, $user, $reason) {
            $clearance = Clearance::query()->lockForUpdate()->findOrFail($clearance->id);
            if (! $clearance->isApproved()) {
                throw ValidationException::withMessages(['status' => 'Only an approved clearance is cancelled. Reload the page.']);
            }
            $move = $clearance->move()->first();
            if ($move !== null) {
                $this->moves->assertUndoable($move);
                $this->moves->markCancelled($move, $user, $reason);
            }
            $clearance->status = ApprovalStatus::Cancelled;
            $clearance->cancelled_by = $user->id;
            $clearance->cancelled_at = now();
            $clearance->cancel_reason = $reason;
            $clearance->save();
            $ids = $clearance->passports()->pluck('passport_entry_id')->all();
            PassportEntry::withTrashed()->whereIn('id', $ids)->where('clearance_id', $clearance->id)->toBase()->update(['clearance_id' => null]);
            foreach ($ids as $id) {
                PassportActivity::record((int) $id, 'accounts', 'settled_undo', 'Clearance cancelled', [
                    ['label' => 'Clearance', 'value' => $clearance->clearance_no],
                    ['label' => 'Reason', 'value' => $reason],
                ], $user);
            }

            return $clearance;
        });
    }

    /**
     * A receipt or refund that paid a cleared passport is not edited or cancelled: the
     * clearance would no longer be true.
     */
    public static function assertEntryFree(CashReceipt|CashPayment|CashTransfer $entry, string $field = 'status'): void
    {
        $ids = match (true) {
            $entry instanceof CashReceipt => DB::table('cash_receipt_passports')->where('cash_receipt_id', $entry->id)->pluck('passport_entry_id'),
            $entry instanceof CashPayment => DB::table('cash_payment_passports')->where('cash_payment_id', $entry->id)->pluck('passport_entry_id'),
            default => collect(),
        };
        $cleared = $ids->isEmpty() ? null : DB::table('passport_entries as p')
            ->join('clearances as c', 'c.id', '=', 'p.clearance_id')
            ->whereIn('p.id', $ids)
            ->select('p.entry_no', 'c.clearance_no')
            ->first();
        if ($cleared !== null) {
            throw ValidationException::withMessages([$field => "Passport #{$cleared->entry_no} on this entry is cleared on {$cleared->clearance_no}. The super admin cancels that clearance first."]);
        }
        // Money belongs to the reference: a receipt without passports may still pay a cleared one.
        if ($entry instanceof CashReceipt && $entry->party_id !== null) {
            $passports = PassportEntry::withTrashed()->where('reference_id', $entry->party_id)->whereNotNull('clearance_id')->get();
            $without = $passports->isEmpty() ? [] : ReferenceMoney::of([$entry->party_id], $entry->id)->approved;
            foreach ($passports as $p) {
                if ((float) PassportMoney::cost($p) - ($without[$p->id] ?? 0) > 0.004) {
                    throw ValidationException::withMessages([$field => "Passport #{$p->entry_no} is cleared and this money pays for it. The super admin cancels that clearance first."]);
                }
            }
        }
    }
}

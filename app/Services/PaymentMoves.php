<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Models\Party;
use App\Models\PassportActivity;
use App\Models\PassportEntry;
use App\Models\PaymentMove;
use App\Models\User;
use App\Support\YearlyNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moving money already received between one party's passports (user, 2026-12-10), e.g. a
 * receipt split equally over 6 passports, then the 2 that reached their visa paid in full from
 * the others' shares. No cash moves: the receipt, the cash book and the party's balance stay.
 *
 * A move takes money out of some passports (what each may give: approved money, a returned one
 * keeping its charge) and puts the same total into others (no more than each owes). Pending
 * until approved (the usual routing), checked again then. A move inside a clearance is
 * approved, returned and cancelled with it (App\Services\Clearances).
 */
class PaymentMoves
{
    public function __construct(private readonly PartySettlement $settlement) {}

    /**
     * Check a move's lines (+ in, - out) against the party's passports now and return them
     * by passport id. $field names the errors.
     *
     * @param  list<array{passport_entry_id: int|string, amount: float|int|string}>  $lines
     * @return array<int, float>
     */
    public function check(Party $party, array $lines, ?int $exceptMoveId = null, ?int $exceptClearanceId = null, string $field = 'lines'): array
    {
        $amounts = [];
        foreach ($lines as $line) {
            $id = (int) $line['passport_entry_id'];
            $amount = round((float) $line['amount'], 2);
            if (isset($amounts[$id])) {
                throw ValidationException::withMessages([$field => 'A passport appears twice in the move.']);
            }
            if (abs($amount) < 0.005) {
                continue;
            }
            $amounts[$id] = $amount;
        }
        $in = round(array_sum(array_filter($amounts, fn (float $a) => $a > 0)), 2);
        $out = round(-array_sum(array_filter($amounts, fn (float $a) => $a < 0)), 2);
        if ($in <= 0 || $out <= 0) {
            throw ValidationException::withMessages([$field => 'Choose where the money comes from and where it goes.']);
        }
        if (abs($in - $out) > 0.004) {
            throw ValidationException::withMessages([$field => 'Money moved in (৳'.number_format($in, 2).') must equal money taken out (৳'.number_format($out, 2).').']);
        }

        $rows = $this->settlement->passports($party, array_keys($amounts), $exceptMoveId, exceptClearanceId: $exceptClearanceId);
        foreach ($amounts as $id => $amount) {
            $row = $rows->get($id);
            $no = $row ? "Passport #{$row['entry_no']}" : 'A chosen passport';
            $message = match (true) {
                $row === null => 'A chosen passport is not this party\'s (or was deleted).',
                $amount < 0 && $row['full_marked'] => "{$no} was marked fully paid on a receipt, so it cannot give money.",
                $amount < 0 && -$amount - $row['can_give'] > 0.004 => "{$no} can give at most ৳".number_format($row['can_give'], 2).'.',
                $amount > 0 && $row['cost'] === null => "{$no} has no price, so it cannot take money.",
                $amount > 0 && $amount - $row['can_take'] > 0.004 => "{$no} owes only ৳".number_format($row['can_take'], 2).' now.',
                default => null,
            };
            if ($message !== null) {
                throw ValidationException::withMessages([$field => $message]);
            }
        }

        return $amounts;
    }

    /**
     * Record a move (pending) with the next number of its year (PM-2026-0001).
     *
     * @param  array{date: string, note?: string|null, lines: list<array{passport_entry_id: int|string, amount: float|int|string}>}  $data
     */
    public function create(Party $party, array $data, User $user, ?int $clearanceId = null): PaymentMove
    {
        return DB::transaction(function () use ($party, $data, $user, $clearanceId) {
            $this->lockPassports(array_map(fn (array $l) => (int) $l['passport_entry_id'], $data['lines']));
            $amounts = $this->check($party, $data['lines'], exceptClearanceId: $clearanceId);

            $move = new PaymentMove([
                'party_id' => $party->id,
                'date' => $data['date'],
                'amount' => round(array_sum(array_filter($amounts, fn (float $a) => $a > 0)), 2),
                'note' => $data['note'] ?? null,
            ]);
            $move->move_no = YearlyNumber::assign($move, $data['date'], 'PM');
            $move->clearance_id = $clearanceId;
            $move->created_by = $user->id;
            $move->updated_by = $user->id;
            $move->status = ApprovalStatus::Pending;
            $move->save();
            foreach ($amounts as $id => $amount) {
                $move->lines()->create(['passport_entry_id' => $id, 'amount' => $amount]);
            }

            return $move->load('lines');
        });
    }

    /**
     * Before approving: the passports can still give and take what the move says.
     */
    public function assertApprovable(PaymentMove $move, string $field = 'status'): void
    {
        $this->lockPassports($move->lines()->pluck('passport_entry_id')->all());
        $this->check($move->party, $this->linesOf($move), $move->id, $move->clearance_id, $field);
    }

    /** After approving: each passport's history says what moved. */
    public function logApproved(PaymentMove $move, User $user): void
    {
        $move->loadMissing('lines.passport:id,entry_no');
        $entries = $move->lines->mapWithKeys(fn ($l) => [$l->passport_entry_id => $l->passport?->entry_no]);
        foreach ($move->lines as $line) {
            $in = (float) $line->amount > 0;
            $others = $move->lines->filter(fn ($l) => ((float) $l->amount > 0) !== $in)
                ->map(fn ($l) => '#'.$entries[$l->passport_entry_id])->implode(', ');
            PassportActivity::record($line->passport_entry_id, 'accounts', 'payment_move',
                $in ? 'Payment moved in' : 'Payment moved out', [
                    ['label' => 'Move', 'value' => $move->move_no],
                    ['label' => 'Amount', 'value' => '৳'.number_format(abs((float) $line->amount), 2)],
                    ['label' => $in ? 'From' : 'To', 'value' => $others],
                ], $user);
        }
    }

    /**
     * Cancel an approved move (the super admin): it stays on record and stops counting. Refused
     * while a passport it moved money into is cleared, or has since given that money away.
     */
    public function cancel(PaymentMove $move, User $user, string $reason): PaymentMove
    {
        return DB::transaction(function () use ($move, $user, $reason) {
            $move = PaymentMove::query()->lockForUpdate()->findOrFail($move->id);
            if (! $move->isApproved()) {
                throw ValidationException::withMessages(['status' => 'Only an approved move is cancelled. Reload the page.']);
            }
            $this->assertUndoable($move);
            $this->markCancelled($move, $user, $reason);

            return $move;
        });
    }

    /**
     * Whether the move can stop counting: no passport in it is cleared by another clearance,
     * and the passports it put money into still hold it.
     */
    public function assertUndoable(PaymentMove $move): void
    {
        $lines = $move->lines()->get();
        $this->lockPassports($lines->pluck('passport_entry_id')->all());
        $rows = $this->settlement->passports($move->party, $lines->pluck('passport_entry_id')->all());
        foreach ($lines as $line) {
            $row = $rows->get($line->passport_entry_id);
            if ($row === null) {
                continue;
            }
            if ($row['cleared'] !== null && $row['cleared']['id'] !== $move->clearance_id) {
                throw ValidationException::withMessages(['status' => "Passport #{$row['entry_no']} is cleared on {$row['cleared']['clearance_no']}: cancel that clearance first."]);
            }
            if ((float) $line->amount > 0 && $row['paid'] - (float) $line->amount < -0.004) {
                throw ValidationException::withMessages(['status' => "Passport #{$row['entry_no']} has since given this money away: cancel that move first."]);
            }
        }
    }

    public function markCancelled(PaymentMove $move, User $user, string $reason): void
    {
        $move->status = ApprovalStatus::Cancelled;
        $move->cancelled_by = $user->id;
        $move->cancelled_at = now();
        $move->cancel_reason = $reason;
        $move->save();
    }

    /**
     * @return list<array{passport_entry_id: int, amount: float}>
     */
    public function linesOf(PaymentMove $move): array
    {
        return $move->lines()->get()
            ->map(fn ($l) => ['passport_entry_id' => (int) $l->passport_entry_id, 'amount' => (float) $l->amount])
            ->values()->all();
    }

    /**
     * Lock the passports' rows, so two moves or receipts never use the same money at once.
     *
     * @param  list<int>  $ids
     */
    public function lockPassports(array $ids): void
    {
        PassportEntry::withTrashed()->whereIn('id', $ids)->lockForUpdate()->pluck('id');
    }

    /**
     * The party's moves, newest first (clearances' moves too), with their lines.
     *
     * @return Collection<int, PaymentMove>
     */
    public function forParty(Party $party): Collection
    {
        return PaymentMove::query()
            ->where('party_id', $party->id)
            ->with(['lines.passport:id,entry_no,passport_name,passport_number', 'creator:id,name', 'approver:id,name', 'clearance:id,clearance_no'])
            ->orderByDesc('date')->orderByDesc('id')
            ->get();
    }
}

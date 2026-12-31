<?php

namespace App\Support;

use App\Enums\ApprovalStatus;
use App\Enums\BusinessType;
use App\Enums\CashPaymentType;
use App\Enums\PartyType;
use App\Models\PassportEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A reference's money over its passports (user, 2026-12-19: "I don't want split equally").
 *
 * Money received belongs to the reference, not to single passports. It pays what the
 * reference's passports owe now (App\Support\StepCharges), step by step: every medical slip charge first, then Fit,
 * Calling, Visa and Flight, the oldest entry first. What is left is the reference's advance,
 * used as soon as another passport owes something. It is worked out each time from the receipts,
 * moves and refunds, so nothing stored changes: receipts, the cash book and the ledger stay.
 *
 * - All of it is one pot, also what older receipts had split over their passports: it fills a
 *   passport's step in full before the next one's, whatever its company.
 * - A payment move is kept: the money moved in is placed first, the passport that gave it is
 *   filled up again only after the others.
 * - Cleared passports are filled first, up to their whole cost: a clearance stays true.
 * - What nobody owes goes back to passports an older receipt named (a returned one first, so
 *   its extra can be refunded), else it is the advance.
 * - Approved money is placed first, then receipts waiting for approval on top.
 *
 * All in cents.
 */
class ReferenceMoney
{
    /**
     * @param  array<int, float>  $approved  passport id => approved money on it (net of refunds)
     * @param  array<int, float>  $all  the same with receipts waiting for approval
     * @param  array<int, float>  $advance  party id => approved money no passport owes
     * @param  array<int, float>  $advanceAll  the same with waiting receipts
     */
    private function __construct(
        public readonly array $approved,
        public readonly array $all,
        public readonly array $advance,
        public readonly array $advanceAll,
    ) {}

    /**
     * The money of these references (null: all). $exceptReceiptId leaves out the receipt being
     * edited, $exceptPaymentId the refund being edited.
     *
     * @param  list<int>|null  $partyIds
     */
    public static function of(?array $partyIds = null, ?int $exceptReceiptId = null, ?int $exceptPaymentId = null): self
    {
        if ($partyIds === []) {
            return new self([], [], [], []);
        }

        $passports = PassportEntry::withTrashed()
            ->whereNotNull('reference_id')
            ->when($partyIds !== null, fn ($q) => $q->whereIn('reference_id', $partyIds))
            ->orderBy('entry_no')
            ->get(['id', 'entry_no', 'reference_id', 'company_id', 'price', 'current_stage', 'stage_status',
                'current_return_id', 'return_charge', 'slip_charge', 'return_step', 'clearance_id', 'deleted_at']);
        $referenceOf = $passports->pluck('reference_id', 'id');

        // party id => cents; and per passport what receipts and refunds named, and net moves.
        $pot = ['approved' => [], 'waiting' => []];
        $named = [];
        $moves = [];
        $add = function (string $kind, int $party, ?int $passport, float $amount) use (&$pot, &$named, &$moves, $referenceOf) {
            $cents = (int) round($amount * 100);
            if ($kind !== 'moved') {
                $pot[$kind][$party] = ($pot[$kind][$party] ?? 0) + $cents;
            }
            if ($passport !== null && (int) ($referenceOf[$passport] ?? 0) === $party) {
                $named[$passport] = ($named[$passport] ?? 0) + $cents;
                if ($kind === 'moved') {
                    $moves[$passport] = ($moves[$passport] ?? 0) + $cents;
                }
            }
        };
        self::received($add, $partyIds, $exceptReceiptId);
        self::moved($add, $partyIds);
        self::refunded($add, $partyIds, $exceptPaymentId);

        $approved = [];
        $all = [];
        $advance = [];
        $advanceAll = [];
        $byParty = $passports->groupBy('reference_id');
        $parties = collect([...$byParty->keys(), ...array_keys($pot['approved']), ...array_keys($pot['waiting'])])->unique();
        foreach ($parties as $party) {
            $mine = $byParty->get($party, collect());
            $targets = self::targets($mine);
            $none = array_fill_keys($mine->pluck('id')->all(), 0);

            [$first, $left] = self::place($none, $pot['approved'][$party] ?? 0, $targets, $named, $moves);
            [$second, $leftAll] = self::place($first, $left + ($pot['waiting'][$party] ?? 0), $targets, $named, $moves);

            foreach ($first as $id => $cents) {
                $approved[$id] = $cents / 100;
                $all[$id] = $second[$id] / 100;
            }
            $advance[$party] = $left / 100;
            $advanceAll[$party] = $leftAll / 100;
        }

        return new self($approved, $all, $advance, $advanceAll);
    }

    /**
     * What each reference's passports cost now (party id => taka): the steps done, a returned
     * passport's return charge, a cleared one's whole cost; the pot pays these before anything
     * is left over (App\Support\PartyBalance, user 2026-12-31).
     *
     * @param  list<int>  $partyIds
     * @return array<int, float>
     */
    public static function charged(array $partyIds): array
    {
        if ($partyIds === []) {
            return [];
        }
        $passports = PassportEntry::withTrashed()
            ->whereIn('reference_id', $partyIds)
            ->orderBy('entry_no')
            ->get(['id', 'entry_no', 'reference_id', 'company_id', 'price', 'current_stage', 'stage_status',
                'current_return_id', 'return_charge', 'slip_charge', 'return_step', 'clearance_id', 'deleted_at']);

        return $passports->groupBy('reference_id')
            ->map(fn (Collection $mine) => array_sum(self::targets($mine)['due']) / 100)
            ->all();
    }

    /**
     * What each passport owes, reached step by step: per charge (in order: slip, Fit, Calling, Visa,
     * Flight) the cents owed up to it.
     * A deleted passport owes nothing, nor does one without a price.
     *
     * @param  Collection<int, PassportEntry>  $passports
     * @return array{levels: array<int, list<int>>, due: array<int, int>, cleared: list<int>, order: list<int>}
     */
    private static function targets(Collection $passports): array
    {
        $charges = app(StepCharges::class);
        $keys = StepCharges::CHARGES;
        $levels = [];
        $due = [];
        $cleared = [];
        foreach ($passports as $p) {
            if ($p->clearance_id !== null) {
                $due[$p->id] = (int) round((float) PassportMoney::cost($p) * 100);
                $cleared[] = $p->id;

                continue;
            }
            if ($p->trashed()) {
                $due[$p->id] = 0;

                continue;
            }
            $steps = $charges->breakdown($p) ?? [];
            $sum = 0;
            foreach ($keys as $key) {
                $sum += (int) round(($steps[$key] ?? 0) * 100);
                $levels[$p->id][] = $sum;
            }
            $due[$p->id] = $sum;
        }

        // Extra money sits on returned (and deleted) passports first, then the others.
        $order = $passports->sortBy(fn (PassportEntry $p) => [$p->trashed() || $p->current_return_id !== null ? 0 : 1, $p->entry_no])
            ->pluck('id')->values()->all();

        return ['levels' => $levels, 'due' => $due, 'cleared' => $cleared, 'order' => $order];
    }

    /**
     * Put the pot on what is owed, on top of what is placed already. Returns the passports'
     * money and the rest of the pot (below 0: refunded more than was received).
     *
     * @param  array<int, int>  $money  passport id => cents
     * @param  array{levels: array<int, list<int>>, due: array<int, int>, cleared: list<int>, order: list<int>}  $targets
     * @param  array<int, int>  $named  passport id => cents older receipts and refunds named for it
     * @param  array<int, int>  $moves  passport id => cents moved in (+) or out (-)
     * @return array{0: array<int, int>, 1: int}
     */
    private static function place(array $money, int $pot, array $targets, array $named, array $moves): array
    {
        $fill = function (int $id, int $upTo) use (&$money, &$pot) {
            $add = min(max(0, $pot), max(0, $upTo - $money[$id]));
            $money[$id] += $add;
            $pot -= $add;
        };

        foreach ($targets['cleared'] as $id) {
            $fill($id, $targets['due'][$id]);
        }
        foreach ($targets['levels'] as $id => $owed) {
            $fill($id, min($targets['due'][$id], max(0, $moves[$id] ?? 0)));
        }
        // Step by step, the oldest entry first; who gave money in a move waits for the others.
        foreach ([true, false] as $keepMoves) {
            for ($level = 0; $level < count(StepCharges::CHARGES); $level++) {
                foreach ($targets['levels'] as $id => $owed) {
                    $limit = $targets['due'][$id] + ($keepMoves ? min(0, $moves[$id] ?? 0) : 0);
                    $fill($id, min($owed[$level], $limit));
                }
            }
        }
        // Nobody owes the rest: on the passports it was named for.
        foreach ($targets['order'] as $id) {
            $fill($id, max($targets['due'][$id], $named[$id] ?? 0));
        }

        return [$money, $pot];
    }

    /** Receipts of a party's recruitment money (cancelled ones never count). */
    private static function received(callable $add, ?array $partyIds, ?int $except): void
    {
        $receipts = DB::table('cash_receipts as r')
            ->join('parties as p', 'p.id', '=', 'r.party_id')
            ->where('p.type', PartyType::Client->value)
            ->where('r.business_type', BusinessType::Recruitment->value)
            ->where('r.status', '!=', ApprovalStatus::Cancelled->value)
            ->when($partyIds !== null, fn ($q) => $q->whereIn('r.party_id', $partyIds))
            ->when($except, fn ($q, int $id) => $q->where('r.id', '!=', $id))
            ->get(['r.id', 'r.party_id', 'r.amount', 'r.status']);
        $shares = DB::table('cash_receipt_passports as s')
            ->join('cash_receipts as r', 'r.id', '=', 's.cash_receipt_id')
            ->when($partyIds !== null, fn ($q) => $q->whereIn('r.party_id', $partyIds))
            ->get(['s.cash_receipt_id', 's.passport_entry_id', 's.amount'])
            ->groupBy('cash_receipt_id');
        foreach ($receipts as $r) {
            $kind = $r->status === ApprovalStatus::Approved->value ? 'approved' : 'waiting';
            $rest = (float) $r->amount;
            foreach ($shares->get($r->id, []) as $share) {
                $add($kind, (int) $r->party_id, (int) $share->passport_entry_id, (float) $share->amount);
                $rest -= (float) $share->amount;
            }
            $add($kind, (int) $r->party_id, null, $rest);
        }
    }

    /** Approved payment moves: in to one passport, out of another. */
    private static function moved(callable $add, ?array $partyIds): void
    {
        DB::table('payment_move_lines as l')
            ->join('payment_moves as m', 'm.id', '=', 'l.payment_move_id')
            ->where('m.status', ApprovalStatus::Approved->value)
            ->when($partyIds !== null, fn ($q) => $q->whereIn('m.party_id', $partyIds))
            ->get(['m.party_id', 'l.passport_entry_id', 'l.amount'])
            ->each(fn (object $l) => $add('moved', (int) $l->party_id, (int) $l->passport_entry_id, (float) $l->amount));
    }

    /** Refunds to a party (any not cancelled: the money is spoken for). */
    private static function refunded(callable $add, ?array $partyIds, ?int $except): void
    {
        $refunds = DB::table('cash_payments as c')
            ->join('parties as p', 'p.id', '=', 'c.party_id')
            ->where('p.type', PartyType::Client->value)
            ->where('c.payment_type', CashPaymentType::Refund->value)
            ->where('c.status', '!=', ApprovalStatus::Cancelled->value)
            ->when($partyIds !== null, fn ($q) => $q->whereIn('c.party_id', $partyIds))
            ->when($except, fn ($q, int $id) => $q->where('c.id', '!=', $id))
            ->get(['c.id', 'c.party_id', 'c.amount']);
        $shares = DB::table('cash_payment_passports')->whereIn('cash_payment_id', $refunds->pluck('id'))
            ->get(['cash_payment_id', 'passport_entry_id', 'amount'])->groupBy('cash_payment_id');
        foreach ($refunds as $c) {
            $rest = (float) $c->amount;
            foreach ($shares->get($c->id, []) as $share) {
                $add('approved', (int) $c->party_id, (int) $share->passport_entry_id, -(float) $share->amount);
                $rest -= (float) $share->amount;
            }
            $add('approved', (int) $c->party_id, null, -$rest);
        }
    }
}

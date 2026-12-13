<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Models\Clearance;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Support\PassportMoney;
use App\Support\StepCharges;
use App\Support\Workflow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A party's passports with their money, for settling them (user, 2026-12-10): moving paid
 * money between them (App\Services\PaymentMoves), refunding returned ones and clearing them
 * (App\Services\Clearances).
 *
 * Per passport: cost (price, or the return charge once returned), paid (net), what it could
 * give to another passport (approved money only; a returned one keeps its charge), what it
 * still owes, and whether it can be cleared:
 *
 * - done: Flight done (CLEAR_FROM), not returned; or returned at any step;
 * - nothing waiting for approval on it (receipt, refund or move), no other clearance;
 * - balance 0. One that owes (short) can be cleared with money moved in; one paid more
 *   than it costs (extra) is refunded or its extra moved first.
 */
class PartySettlement
{
    /** The first step whose passports may be cleared once done (user, 2026-12-10). */
    public const CLEAR_FROM = 'flight';

    public function __construct(private readonly Workflow $workflow, private readonly StepCharges $charges) {}

    /**
     * The party's passports (not deleted), or only $ids, keyed by id. $exceptMoveId leaves a
     * move being checked out of "waiting", $exceptClearanceId a clearance being checked.
     *
     * @param  list<int>|null  $ids
     * @return Collection<int, array<string, mixed>>
     */
    public function passports(Party $party, ?array $ids = null, ?int $exceptMoveId = null, ?string $countryCode = null, ?int $exceptClearanceId = null): Collection
    {
        $passports = PassportEntry::query()
            ->where('reference_id', $party->id)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($countryCode, fn ($q, string $code) => $q->whereIn('company_id', DB::table('companies')->where('country_code', $code)->select('id')))
            ->with(['company' => fn ($q) => $q->withTrashed()->select('id', 'name', 'country_code')])
            ->orderBy('entry_no')
            ->get(['id', 'entry_no', 'passport_name', 'passport_number', 'company_id', 'reference_id', 'current_stage', 'stage_status',
                'current_return_id', 'return_charge', 'return_step', 'clearance_id', 'price', 'deleted_at']);
        $all = $passports->pluck('id')->all();
        if ($all === []) {
            return collect();
        }

        $approved = ApprovalStatus::Approved->value;
        $cancelled = ApprovalStatus::Cancelled->value;
        $receipts = DB::table('cash_receipt_passports as crp')
            ->join('cash_receipts as r', 'r.id', '=', 'crp.cash_receipt_id')
            ->join('cash_receipt_lines as l', 'l.id', '=', 'crp.cash_receipt_line_id')
            ->whereIn('crp.passport_entry_id', $all)
            ->selectRaw("crp.passport_entry_id, sum(case when r.status = '{$approved}' then crp.amount else 0 end) as approved")
            ->selectRaw("sum(case when r.status <> '{$approved}' then 1 else 0 end) as waiting")
            ->selectRaw("max(case when r.status = '{$approved}' and l.is_full_payment = 1 then 1 else 0 end) as full_marked")
            ->groupBy('crp.passport_entry_id')
            ->get()->keyBy('passport_entry_id');
        $refunds = DB::table('cash_payment_passports as cpp')
            ->join('cash_payments as cp', 'cp.id', '=', 'cpp.cash_payment_id')
            ->whereIn('cpp.passport_entry_id', $all)
            ->where('cp.status', '!=', $cancelled)
            ->selectRaw('cpp.passport_entry_id, sum(cpp.amount) as refunded')
            ->selectRaw("sum(case when cp.status <> '{$approved}' then 1 else 0 end) as waiting")
            ->groupBy('cpp.passport_entry_id')
            ->get()->keyBy('passport_entry_id');
        $movesWaiting = DB::table('payment_move_lines as pml')
            ->join('payment_moves as pm', 'pm.id', '=', 'pml.payment_move_id')
            ->whereIn('pml.passport_entry_id', $all)
            ->whereIn('pm.status', [ApprovalStatus::Pending->value, ApprovalStatus::Rejected->value])
            ->when($exceptMoveId, fn ($q, int $id) => $q->where('pm.id', '!=', $id))
            ->distinct()->pluck('pml.passport_entry_id')->flip();
        $moved = PassportMoney::movedOf($all);
        $paid = PassportMoney::paidOf($all);
        $clearances = Clearance::query()
            ->whereIn('id', $passports->pluck('clearance_id')->filter()->unique()->values())
            ->pluck('clearance_no', 'id');
        $openClearance = DB::table('clearance_passports as cp')
            ->join('clearances as c', 'c.id', '=', 'cp.clearance_id')
            ->whereIn('cp.passport_entry_id', $all)
            ->whereIn('c.status', [ApprovalStatus::Pending->value, ApprovalStatus::Rejected->value])
            ->when($exceptClearanceId, fn ($q, int $id) => $q->where('c.id', '!=', $id))
            ->pluck('c.clearance_no', 'cp.passport_entry_id');

        $steps = $this->workflow->recordStepKeys();
        $from = array_search(self::CLEAR_FROM, $steps, true);

        return $passports->mapWithKeys(function (PassportEntry $p) use ($receipts, $refunds, $movesWaiting, $moved, $paid, $clearances, $openClearance, $steps, $from) {
            $returned = $p->current_return_id !== null;
            $reached = $returned ? $p->return_step : $this->charges->reached($p->current_stage, $p->stage_status);
            $index = $reached === null ? false : array_search($reached, $steps, true);
            $done = ! $returned && $index !== false && $from !== false && $index >= $from;
            $cost = PassportMoney::cost($p);
            $netPaid = $paid[$p->id] ?? 0.0;
            $refunded = round((float) ($refunds[$p->id]->refunded ?? 0), 2);
            $approvedPaid = round((float) ($receipts[$p->id]->approved ?? 0) + ($moved[$p->id] ?? 0) - $refunded, 2);
            $balance = $cost === null ? null : round($cost - $netPaid, 2);
            // Step payments: what its done steps cost, less what was paid (nothing is paid ahead).
            $owed = $this->charges->dueCost($p);
            $dueNow = $owed === null ? null : round($owed - $netPaid, 2);
            $waiting = (int) ($receipts[$p->id]->waiting ?? 0) > 0 || (int) ($refunds[$p->id]->waiting ?? 0) > 0 || $movesWaiting->has($p->id);
            $fullMarked = ! $returned && (int) ($receipts[$p->id]->full_marked ?? 0) === 1;
            $cleared = $p->clearance_id !== null ? ['id' => $p->clearance_id, 'clearance_no' => $clearances[$p->clearance_id] ?? null] : null;
            $open = $openClearance[$p->id] ?? null;
            $locked = $cleared !== null || $open !== null;

            $blocked = match (true) {
                $cleared !== null => 'Already cleared on '.$cleared['clearance_no'].'.',
                $open !== null => "On clearance {$open}, which waits for approval.",
                ! $returned && ! $done => $this->workflow->label(self::CLEAR_FROM).' is not done yet.',
                $cost === null => 'It has no price.',
                $waiting => 'A receipt, refund or payment move for it waits for approval.',
                $balance < -0.004 => 'Paid ৳'.number_format(-$balance, 2).' more than it costs: refund it or move it first.',
                default => null,
            };

            return [$p->id => [
                'id' => $p->id,
                'entry_no' => $p->entry_no,
                'passport_name' => $p->passport_name,
                'passport_number' => $p->passport_number,
                'company' => ['id' => $p->company_id, 'name' => $p->company?->name, 'country_code' => $p->company?->country_code],
                'is_returned' => $returned,
                'is_done' => $done,
                'reached' => $reached,
                'stage_label' => $returned
                    ? 'Returned · '.$this->charges->label($reached)
                    : ($reached !== null ? $this->charges->label($reached) : ($p->current_stage ? $this->workflow->label($p->current_stage) : 'Passport')),
                'price' => $p->price !== null ? (float) $p->price : null,
                'return_charge' => $returned ? (float) ($p->return_charge ?? 0) : null,
                'cost' => $cost,
                'paid' => $netPaid,
                'moved' => $moved[$p->id] ?? 0.0,
                'refunded' => $refunded,
                // + owes, - paid more (to refund or move).
                'balance' => $balance,
                // What its done steps cost (step payments), and that less what was paid.
                'owed_now' => $owed,
                'due_now' => $dueNow,
                'waiting' => $waiting,
                'full_marked' => $fullMarked,
                'cleared' => $cleared,
                'open_clearance' => $open,
                // What it may give to another passport (approved money; a returned one keeps its charge).
                'can_give' => $locked || $fullMarked
                    ? 0.0
                    : max(0.0, round($approvedPaid - ($returned ? (float) ($cost ?? 0) : 0.0), 2)),
                // What it may take: what it owes now (its done steps), nothing ahead.
                'can_take' => $locked || $dueNow === null ? 0.0 : max(0.0, $dueNow),
                // ready (balance 0), short (owes: move money in) or blocked (why).
                'clear_state' => $blocked !== null ? 'blocked' : (($balance ?? 0) > 0.004 ? 'short' : 'ready'),
                'clear_blocked' => $blocked,
            ]];
        });
    }
}

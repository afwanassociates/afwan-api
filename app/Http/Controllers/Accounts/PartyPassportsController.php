<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\ApprovalStatus;
use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Support\PassportMoney;
use App\Support\PassportPricing;
use App\Support\StepCharges;
use App\Support\Workflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A party's passports by company, each with the receipts that paid toward it
 * and a status: paid (an approved receipt paid it off), pending (the receipt
 * paying it off waits for approval or was returned), part paid (only part
 * payments so far) or unpaid. The cash receive form ticks any passport not
 * paid off by another receipt; with receipt_id, the passports that receipt
 * pays are its own (ticked, and kept even if deleted since). country_code
 * keeps the passports going to that country (their company's country).
 * Each passport has its price, what other receipts paid toward it and its
 * due; one without a price cannot be ticked (the receipt validation refuses it).
 * Step payments (App\Support\StepCharges): `due` is what may be received now (its done steps
 * less what was paid); `due_total` what is left of the whole price. A passport with nothing
 * due now cannot be ticked.
 * A returned passport costs its return charge (the steps it had done; money paid over it
 * is the party's credit, to refund or move): it is left out of the counts and can be ticked
 * only while it owes that charge (or is already on the receipt being edited). A cleared
 * passport is never ticked.
 * On a new receipt (no receipt_id), part-paid passports are must_include: ticked and locked,
 * since every new receipt includes them until they are paid off (user, 2026-12-05).
 */
class PartyPassportsController extends Controller
{
    public function __invoke(Request $request, Party $party, Workflow $workflow, StepCharges $steps): JsonResponse
    {
        Gate::authorize('view', $party);

        $filters = $request->validate([
            'country_code' => ['nullable', 'string', 'size:2'],
            'receipt_id' => ['nullable', 'integer', Rule::exists('cash_receipts', 'id')],
        ]);
        $receiptId = isset($filters['receipt_id']) ? (int) $filters['receipt_id'] : null;
        $country = isset($filters['country_code']) ? strtoupper($filters['country_code']) : null;

        $payments = DB::table('cash_receipt_passports')
            ->join('cash_receipts', 'cash_receipts.id', '=', 'cash_receipt_passports.cash_receipt_id')
            ->join('cash_receipt_lines', 'cash_receipt_lines.id', '=', 'cash_receipt_passports.cash_receipt_line_id')
            ->select('cash_receipt_passports.passport_entry_id', 'cash_receipt_passports.amount', 'cash_receipts.id', 'cash_receipts.receipt_no', 'cash_receipts.date', 'cash_receipts.status', 'cash_receipt_lines.is_full_payment')
            ->orderBy('cash_receipts.date')
            ->orderBy('cash_receipts.id');

        $passports = PassportEntry::withTrashed()
            ->where('reference_id', $party->id)
            // The destination: the company's country (a passport's own country_code is the holder's nationality).
            ->when($country, fn (Builder $q, string $code) => $q->whereIn(
                'company_id',
                DB::table('companies')->where('country_code', $code)->select('id'),
            ))
            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->when($receiptId, fn (Builder $q, int $id) => $q->orWhereIn(
                'id',
                DB::table('cash_receipt_passports')->where('cash_receipt_id', $id)->select('passport_entry_id'),
            )))
            ->with(['company' => fn ($q) => $q->withTrashed()->select('id', 'name', 'country_code')])
            ->orderBy('entry_no')
            ->get(['id', 'entry_no', 'passport_name', 'passport_number', 'country_code', 'company_id', 'reference_id', 'current_stage', 'stage_status', 'current_return_id', 'return_charge', 'clearance_id', 'deleted_at', 'price', 'price_source']);

        $paid = $payments->whereIn('cash_receipt_passports.passport_entry_id', $passports->pluck('id'))->get()->groupBy('passport_entry_id');
        // What other receipts paid toward each passport (its share of their lines).
        $shares = PassportPricing::shares($receiptId)
            ->whereIn('crp.passport_entry_id', $passports->pluck('id'))
            ->pluck('paid', 'passport_entry_id');
        // Everything paid toward each (receipts, moves, refunds), for its status.
        $net = PassportMoney::paidOf($passports->pluck('id')->all());

        $mustInclude = $receiptId === null && $country !== null
            ? PassportPricing::openPartPaid($party->id, $country)->keys()->flip()
            : collect();

        $groups = $passports->groupBy('company_id')->map(function (Collection $rows) use ($paid, $shares, $net, $receiptId, $workflow, $mustInclude, $steps) {
            $list = $rows->map(function (PassportEntry $passport) use ($paid, $shares, $net, $receiptId, $workflow, $mustInclude, $steps) {
                /** @var Collection<int, object> $receipts */
                $receipts = $paid->get($passport->id, collect());
                $full = $receipts->first(fn (object $r) => (bool) $r->is_full_payment);
                // What it costs: its price, or once returned its return charge.
                $price = PassportMoney::cost($passport);
                $netPaid = $net[$passport->id] ?? 0.0;
                // Settled: what was paid (receipts and moves) covers the price, with or without a
                // receipt marked full payment.
                $settled = $price !== null && $netPaid > 0.004 && $price - $netPaid <= 0.004;
                $waiting = $receipts->contains(fn (object $r) => $r->status !== ApprovalStatus::Approved->value);
                $status = match (true) {
                    $full !== null && $full->status === ApprovalStatus::Approved->value => 'paid',
                    $settled && ! $waiting => 'paid',
                    $full !== null, $settled => 'pending',
                    $receipts->isNotEmpty(), $netPaid > 0.004 => 'part_paid',
                    default => 'unpaid',
                };
                $onThisReceipt = $receiptId !== null && $receipts->contains(fn (object $r) => (int) $r->id === $receiptId);
                $paidOffElsewhere = $receipts->contains(fn (object $r) => (bool) $r->is_full_payment && (int) $r->id !== $receiptId);
                // Or other receipts already cover its price (paid off in parts).
                $settledElsewhere = $price !== null && isset($shares[$passport->id]) && $price - (float) $shares[$passport->id] <= 0.004;
                $paidSoFar = round((float) ($shares[$passport->id] ?? 0), 2);
                // What its done steps cost (the whole price once flown, or without step amounts).
                $owed = $steps->dueCost($passport);
                $dueNow = $owed === null ? null : round(max(0.0, $owed - $paidSoFar), 2);

                return [
                    'id' => $passport->id,
                    'entry_no' => $passport->entry_no,
                    'passport_name' => $passport->passport_name,
                    'passport_number' => $passport->passport_number,
                    'country_code' => $passport->country_code,
                    'stage' => $passport->current_return_id !== null ? 'Returned'
                        : ($passport->current_stage ? $workflow->label($passport->current_stage) : null),
                    'is_deleted' => $passport->trashed(),
                    'is_returned' => $passport->current_return_id !== null,
                    // A returned passport still owing its return charge may be paid for.
                    'return_charge' => $passport->current_return_id !== null ? (float) ($passport->return_charge ?? 0) : null,
                    'is_cleared' => $passport->clearance_id !== null,
                    'status' => $status,
                    // Every receipt that paid toward it, oldest first.
                    'receipts' => $receipts->map(fn (object $r) => [
                        'id' => (int) $r->id,
                        'receipt_no' => $r->receipt_no,
                        'is_full_payment' => (bool) $r->is_full_payment,
                        'is_approved' => $r->status === ApprovalStatus::Approved->value,
                    ])->values(),
                    // On the receipt being edited: ticked, and the form may untick it.
                    'on_this_receipt' => $onThisReceipt,
                    // The locked price (the party's rate, else the company's standard rate, or special).
                    'price' => $price,
                    'price_source' => $passport->price_source,
                    // Paid toward it on other receipts (approved or waiting); what may be received
                    // now (its done steps), and what is left of the whole price.
                    'paid' => $paidSoFar,
                    'due' => $dueNow,
                    'due_total' => $price === null ? null : round($price - $paidSoFar, 2),
                    'step' => $passport->current_return_id === null ? $steps->label($steps->reachedOf($passport)) : null,
                    // Not paid off by another receipt, not deleted, not returned and with a price
                    // (unless already on this one).
                    // Part paid: on every new receipt until paid off (ticked, cannot be unticked).
                    'must_include' => $mustInclude->has($passport->id),
                    // A returned one only while it owes its return charge; never a cleared one.
                    'can_tick' => ! $paidOffElsewhere && ! $settledElsewhere && ($onThisReceipt || (! $passport->trashed() && $passport->clearance_id === null
                        && $price !== null && $dueNow !== null && $dueNow > 0.004)),
                ];
            })->values();

            return [
                'company' => [
                    'id' => $rows->first()->company_id,
                    'name' => $rows->first()->company?->name,
                    'country_code' => $rows->first()->company?->country_code,
                ],
                'counts' => self::counts($list),
                'passports' => $list,
            ];
        })->sortBy(fn (array $group) => mb_strtolower((string) $group['company']['name']))->values();

        return response()->json([
            'data' => $groups,
            'meta' => ['counts' => self::counts($groups->pluck('passports')->flatten(1))],
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $passports
     * @return array{total: int, paid: int, pending: int, part_paid: int, unpaid: int}
     */
    private static function counts(Collection $passports): array
    {
        // Returned passports cost nothing: not counted.
        $passports = $passports->reject(fn (array $p) => $p['is_returned']);

        return [
            'total' => $passports->count(),
            'paid' => $passports->where('status', 'paid')->count(),
            'pending' => $passports->where('status', 'pending')->count(),
            'part_paid' => $passports->where('status', 'part_paid')->count(),
            'unpaid' => $passports->where('status', 'unpaid')->count(),
        ];
    }
}

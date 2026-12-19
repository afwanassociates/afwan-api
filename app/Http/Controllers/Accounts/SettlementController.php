<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\ApprovalStatus;
use App\Enums\PartyType;
use App\Http\Controllers\Controller;
use App\Models\Clearance;
use App\Models\Party;
use App\Models\PaymentMove;
use App\Services\Clearances;
use App\Services\PartySettlement;
use App\Services\PaymentMoves;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Settling a party's passports (user, 2026-12-10): its passports with their money, payment
 * moves between them, and clearances (with the letter's figures). Approval goes through the
 * approval queue; the super admin cancels an approved move or clearance here.
 */
class SettlementController extends Controller
{
    public function __construct(
        private readonly PartySettlement $settlement,
        private readonly PaymentMoves $moves,
        private readonly Clearances $clearances,
    ) {}

    /**
     * GET /accounts/parties/{party}/settlement — the party's passports (money, what each may
     * give or take, whether it can be cleared), its moves and its clearances.
     */
    public function show(Request $request, Party $party): JsonResponse
    {
        Gate::authorize('view', $party);
        abort_unless($party->type === PartyType::Client, 404);
        $filters = $request->validate(['country_code' => ['nullable', 'string', 'size:2']]);

        $user = $request->user();

        return response()->json([
            'passports' => $this->settlement->passports($party, countryCode: isset($filters['country_code']) ? strtoupper($filters['country_code']) : null)->values(),
            'moves' => $this->moves->forParty($party)->map(fn (PaymentMove $m) => [
                ...$this->moveData($m),
                'can' => ['delete' => $user->can('delete', $m)],
            ])->values(),
            'clearances' => Clearance::query()->where('party_id', $party->id)
                ->with(['passports.passport:id,entry_no,passport_name,passport_number', 'creator:id,name', 'approver:id,name'])
                ->orderByDesc('date')->orderByDesc('id')->get()
                ->map(fn (Clearance $c) => [
                    ...$this->clearanceSummary($c),
                    'can' => ['delete' => $user->can('delete', $c)],
                ])->values(),
            'clear_from' => PartySettlement::CLEAR_FROM,
            'can' => ['prepare' => $user->can('create', PaymentMove::class)],
        ]);
    }

    /** POST /accounts/parties/{party}/payment-moves */
    public function storeMove(Request $request, Party $party): JsonResponse
    {
        Gate::authorize('create', PaymentMove::class);
        abort_unless($party->type === PartyType::Client, 404);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:2', 'max:200'],
            'lines.*.passport_entry_id' => ['required', 'integer'],
            'lines.*.amount' => ['required', 'numeric', 'decimal:0,2', 'between:-9999999999,9999999999'],
        ], ['lines.required' => 'Choose where the money comes from and where it goes.', 'lines.min' => 'Choose where the money comes from and where it goes.']);

        $move = $this->moves->create($party, $data, $request->user());

        return response()->json(['data' => $this->moveData($move->fresh(['lines.passport', 'creator', 'approver', 'clearance']))], 201);
    }

    /** DELETE /accounts/payment-moves/{move} — one not approved yet (it never counted). */
    public function destroyMove(PaymentMove $move): JsonResponse
    {
        Gate::authorize('delete', $move);
        $move->delete();

        return response()->json(null, 204);
    }

    /** POST /accounts/parties/{party}/clearances */
    public function storeClearance(Request $request, Party $party): JsonResponse
    {
        Gate::authorize('create', Clearance::class);
        abort_unless($party->type === PartyType::Client, 404);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'passport_ids' => ['required', 'array', 'min:1', 'max:200'],
            'passport_ids.*' => ['integer', 'distinct'],
            'moves' => ['nullable', 'array', 'max:200'],
            'moves.*.passport_entry_id' => ['required', 'integer'],
            'moves.*.amount' => ['required', 'numeric', 'decimal:0,2', 'between:-9999999999,9999999999'],
        ], ['passport_ids.required' => 'Tick the passports to clear.']);

        $clearance = $this->clearances->create($party, $data, $request->user());

        return response()->json(['data' => $this->clearanceSummary($clearance->fresh(['passports.passport', 'creator', 'approver']))], 201);
    }

    /** DELETE /accounts/clearances/{clearance} — one not approved yet, with its move. */
    public function destroyClearance(Clearance $clearance): JsonResponse
    {
        Gate::authorize('delete', $clearance);
        DB::transaction(fn () => $clearance->delete());

        return response()->json(null, 204);
    }

    /**
     * GET /accounts/clearances/{clearance} — everything the clearance letter shows.
     */
    public function clearance(Clearance $clearance): JsonResponse
    {
        Gate::authorize('view', $clearance);
        $clearance->load(['party', 'passports.passport.company' => fn ($q) => $q->withTrashed(), 'move.lines.passport:id,entry_no,passport_name',
            'creator:id,name', 'approver:id,name', 'canceller:id,name', 'returner:id,name']);
        $ids = $clearance->passports->pluck('passport_entry_id')->all();

        // The receipts and refunds behind each passport.
        $receipts = DB::table('cash_receipt_passports as crp')
            ->join('cash_receipts as r', 'r.id', '=', 'crp.cash_receipt_id')
            ->whereIn('crp.passport_entry_id', $ids)
            ->orderBy('r.date')->orderBy('r.id')
            ->get(['crp.passport_entry_id', 'r.receipt_no', 'r.date', 'crp.amount'])
            ->groupBy('passport_entry_id');
        $refunds = DB::table('cash_payment_passports as cpp')
            ->join('cash_payments as p', 'p.id', '=', 'cpp.cash_payment_id')
            ->whereIn('cpp.passport_entry_id', $ids)
            ->where('p.status', '!=', ApprovalStatus::Cancelled->value)
            ->orderBy('p.date')->orderBy('p.id')
            ->get(['cpp.passport_entry_id', 'p.payment_no', 'p.date', 'cpp.amount'])
            ->groupBy('passport_entry_id');
        $moves = DB::table('payment_move_lines as l')
            ->join('payment_moves as m', 'm.id', '=', 'l.payment_move_id')
            ->whereIn('l.passport_entry_id', $ids)
            ->where(fn ($q) => $q->where('m.status', ApprovalStatus::Approved->value)->orWhere('m.clearance_id', $clearance->id))
            ->orderBy('m.date')->orderBy('m.id')
            ->get(['l.passport_entry_id', 'm.move_no', 'm.date', 'l.amount'])
            ->groupBy('passport_entry_id');
        $money = fn ($rows, string $no) => collect($rows)->map(fn ($r) => [
            'no' => $r->{$no}, 'date' => $r->date, 'amount' => round((float) $r->amount, 2),
        ])->values();

        $party = $clearance->party;

        return response()->json(['data' => [
            ...$this->clearanceSummary($clearance),
            'party' => [
                'id' => $party->id, 'code' => $party->code, 'name' => $party->name,
                'kind_label' => $party->kind?->label(), 'rl_number' => $party->rl_number,
                'mobile' => $party->mobile, 'address' => $party->address,
            ],
            'note' => $clearance->note,
            'returned_by' => $clearance->returner?->name,
            'return_reason' => $clearance->return_reason,
            'cancelled_by' => $clearance->canceller?->name,
            'cancelled_at' => $clearance->cancelled_at?->toIso8601String(),
            'cancel_reason' => $clearance->cancel_reason,
            'move' => $clearance->move ? $this->moveData($clearance->move) : null,
            'passports' => $clearance->passports->map(fn ($p) => [
                'id' => $p->passport_entry_id,
                'entry_no' => $p->passport?->entry_no,
                'passport_name' => $p->passport?->passport_name,
                'passport_number' => $p->passport?->passport_number,
                'company' => $p->passport?->company?->name,
                'kind' => $p->kind,
                'stage_label' => $p->stage_label,
                'price' => (float) $p->price,
                'paid' => (float) $p->paid,
                'refunded' => (float) $p->refunded,
                'receipts' => $money($receipts->get($p->passport_entry_id, []), 'receipt_no'),
                'refunds' => $money($refunds->get($p->passport_entry_id, []), 'payment_no'),
                'moves' => $money($moves->get($p->passport_entry_id, []), 'move_no'),
            ])->sortBy('entry_no')->values(),
        ]]);
    }

    /** GET /accounts/payment-moves/{move} */
    public function move(PaymentMove $move): JsonResponse
    {
        Gate::authorize('view', $move);

        return response()->json(['data' => [
            ...$this->moveData($move->load(['lines.passport', 'creator', 'approver', 'clearance'])),
            'party' => ['id' => $move->party->id, 'code' => $move->party->code, 'name' => $move->party->name],
        ]]);
    }

    /**
     * POST /accounts/approvals/{type}/{id}/cancel — the super admin cancels an approved
     * payment move or clearance: kept on record, out of the books.
     */
    public function cancel(Request $request, string $type, int $id): JsonResponse
    {
        $entry = match ($type) {
            'payment-moves' => PaymentMove::query()->findOrFail($id),
            'clearances' => Clearance::query()->findOrFail($id),
            default => abort(404),
        };
        Gate::authorize('cancel', $entry);
        $reason = trim($request->validate(
            ['reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Write why it is cancelled.'],
        )['reason']);

        $entry = $entry instanceof Clearance
            ? $this->clearances->cancel($entry, $request->user(), $reason)
            : $this->moves->cancel($entry, $request->user(), $reason);

        return response()->json(['data' => ['status' => $entry->status->value, 'status_label' => $entry->status->label()]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function moveData(PaymentMove $move): array
    {
        return [
            'id' => $move->id,
            'move_no' => $move->move_no,
            'date' => $move->date->format('Y-m-d'),
            'amount' => (float) $move->amount,
            'note' => $move->note,
            'status' => $move->status->value,
            'status_label' => $move->status->label(),
            'return_reason' => $move->return_reason,
            'cancel_reason' => $move->cancel_reason,
            'clearance' => $move->clearance ? ['id' => $move->clearance->id, 'clearance_no' => $move->clearance->clearance_no] : null,
            'prepared_by' => $move->creator?->name,
            'approved_by' => $move->approver?->name,
            'lines' => $move->lines->map(fn ($l) => [
                'passport_entry_id' => $l->passport_entry_id,
                'entry_no' => $l->passport?->entry_no,
                'passport_name' => $l->passport?->passport_name,
                'amount' => (float) $l->amount,
            ])->sortBy('entry_no')->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clearanceSummary(Clearance $clearance): array
    {
        return [
            'id' => $clearance->id,
            'clearance_no' => $clearance->clearance_no,
            'date' => $clearance->date->format('Y-m-d'),
            'amount' => (float) $clearance->amount,
            'status' => $clearance->status->value,
            'status_label' => $clearance->status->label(),
            'return_reason' => $clearance->return_reason,
            'prepared_by' => $clearance->creator?->name,
            'approved_by' => $clearance->approver?->name,
            'approved_at' => $clearance->approved_at?->toIso8601String(),
            'passports' => $clearance->passports->map(fn ($p) => [
                'id' => $p->passport_entry_id,
                'entry_no' => $p->passport?->entry_no,
                'passport_name' => $p->passport?->passport_name,
                'passport_number' => $p->passport?->passport_number,
                'kind' => $p->kind,
                'stage_label' => $p->stage_label,
                'price' => (float) $p->price,
            ])->sortBy('entry_no')->values(),
        ];
    }
}

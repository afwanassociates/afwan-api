<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\EditRequestStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Accounts\StoreCashPaymentRequest;
use App\Http\Requests\Accounts\StoreCashReceiptRequest;
use App\Http\Requests\Accounts\StoreCashTransferRequest;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\CashTransfer;
use App\Models\EntryEditRequest;
use App\Models\User;
use App\Services\EntryEdits;
use App\Support\ApprovalQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Edit and cancel requests for approved cash entries (App\Services\EntryEdits): the accounts
 * team asks (and saves the corrected entry); the super admin allows, approves, sends back or
 * declines. Each entry's history lists its requests with what they changed.
 */
class EditRequestController extends Controller
{
    /** The entry types that may be corrected, as in the approval routes. */
    private const TYPES = ['cash-receipts', 'cash-payments', 'cash-transfers'];

    /** The Approvals page tab => the request statuses it lists. */
    private const STAGES = [
        'requests' => [EditRequestStatus::Requested, EditRequestStatus::Granted],
        // Approved edits stay listed under the waiting ones (user, 2026-12-13).
        'approval' => [EditRequestStatus::Submitted, EditRequestStatus::Approved],
    ];

    public function __construct(private readonly EntryEdits $edits) {}

    /**
     * GET /edit-requests?stage=requests|approval — open requests, oldest first: the ones
     * waiting for the super admin's yes and the allowed ones not edited yet, or the edited
     * drafts waiting for approval, then the approved edits (newest first) with what they changed.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['stage' => ['sometimes', Rule::in(array_keys(self::STAGES))]]);
        $statuses = array_map(fn (EditRequestStatus $s) => $s->value, self::STAGES[$filters['stage'] ?? 'requests']);

        $requests = EntryEditRequest::query()
            ->whereIn('status', $statuses)
            // Approved cancels are on the Cancelled entries tab, not here.
            ->when(($filters['stage'] ?? 'requests') === 'approval', fn ($q) => $q->where('kind', EntryEditRequest::KIND_EDIT))
            ->with(['requester:id,name', 'granter:id,name', 'submitter:id,name', 'decider:id,name'])
            ->with(['entry' => fn (MorphTo $morph) => $morph->morphWith([
                CashReceipt::class => ['party', 'ownerLoan:id,payment_no'],
                CashPayment::class => ['party'],
            ])])
            // Waiting first (oldest first), then the approved ones (newest first).
            ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END', [EditRequestStatus::Approved->value])
            ->orderByRaw('CASE WHEN status = ? THEN decided_at END DESC', [EditRequestStatus::Approved->value])
            ->orderBy('id')
            ->limit(500)
            ->get();

        return response()->json([
            'data' => $requests->filter(fn (EntryEditRequest $r) => $r->entry !== null)
                ->map(fn (EntryEditRequest $r) => $this->item($r, $request->user()))->values(),
        ]);
    }

    /** POST /edit-requests {type, id, reason, kind?: edit|cancel} — ask to edit or cancel an approved entry. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'id' => ['required', 'integer'],
            'kind' => ['sometimes', Rule::in([EntryEditRequest::KIND_EDIT, EntryEditRequest::KIND_CANCEL])],
            'reason' => ['required', 'string', 'max:1000'],
        ], ['reason.required' => $request->input('kind') === EntryEditRequest::KIND_CANCEL
            ? 'Say why this entry must be cancelled.'
            : 'Say what is wrong and what it should be.']);

        /** @var CashReceipt|CashPayment|CashTransfer|null $entry */
        $entry = $this->entry($data['type'], (int) $data['id']);

        return $this->respond($this->edits->request($entry, trim($data['reason']), $request->user(), $data['kind'] ?? EntryEditRequest::KIND_EDIT), $request->user());
    }

    /**
     * GET /history/{type}/{id} — the entry's edit and cancel requests, oldest first, with who
     * asked and decided, and what each approved one changed (everyone on the Approvals page;
     * the accounts staff see every entry in the cash lists too).
     */
    public function history(string $type, int $id): JsonResponse
    {
        $entry = $this->entry($type, $id);

        $requests = $entry->editRequests()
            ->with(['requester:id,name', 'granter:id,name', 'submitter:id,name', 'decider:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (EntryEditRequest $r) => [
                'id' => $r->id,
                'kind' => $r->kind,
                'status' => $r->status->value,
                'status_label' => $r->statusLabel(),
                'reason' => $r->reason,
                'requested_by' => $r->requester?->name,
                'requested_at' => $r->requested_at?->toIso8601String(),
                'granted_by' => $r->granter?->name,
                'granted_at' => $r->granted_at?->toIso8601String(),
                'submitted_by' => $r->submitter?->name,
                'submitted_at' => $r->submitted_at?->toIso8601String(),
                'decided_by' => $r->decider?->name,
                'decided_at' => $r->decided_at?->toIso8601String(),
                'decline_reason' => $r->decline_reason,
                'changes' => $r->applied_changes ?? [],
                'snapshot' => $r->snapshot,
            ])->values();

        return response()->json(['data' => [
            'entry' => [
                ...ApprovalQueue::describe($type, $entry),
                'id' => $entry->id,
                'date' => $entry->date->format('Y-m-d'),
                'amount' => (float) $entry->amount,
                'status' => $entry->status->value,
                'status_label' => $entry->status->label(),
                'prepared_by' => $entry->creator?->name,
                'approved_by' => $entry->approver?->name,
                'approved_at' => $entry->approved_at?->toIso8601String(),
                'cancelled_by' => $entry->canceller?->name,
                'cancelled_at' => $entry->cancelled_at?->toIso8601String(),
                'cancel_reason' => $entry->cancel_reason,
            ],
            'requests' => $requests,
        ]]);
    }

    /**
     * @return CashReceipt|CashPayment|CashTransfer
     */
    private function entry(string $type, int $id): Model
    {
        abort_unless(in_array($type, self::TYPES, true), 404);
        $entry = ApprovalQueue::find($type, $id);
        abort_if($entry === null, 404);

        return $entry;
    }

    public function grant(Request $request, EntryEditRequest $editRequest): JsonResponse
    {
        return $this->respond($this->edits->grant($editRequest, $request->user()), $request->user());
    }

    public function decline(Request $request, EntryEditRequest $editRequest): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Say why the edit is declined.']);

        return $this->respond($this->edits->decline($editRequest, $request->user(), trim($data['reason'])), $request->user());
    }

    public function approve(Request $request, EntryEditRequest $editRequest): JsonResponse
    {
        return $this->respond($this->edits->approve($editRequest, $request->user()), $request->user());
    }

    public function sendBack(Request $request, EntryEditRequest $editRequest): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Say what to fix.']);

        return $this->respond($this->edits->sendBack($editRequest, $request->user(), trim($data['reason'])), $request->user());
    }

    /** PUT /cash-receipts/{id}/edit — the corrected receipt, saved as the request's draft. */
    public function submitReceipt(StoreCashReceiptRequest $request, CashReceipt $cashReceipt): JsonResponse
    {
        return $this->respond($this->edits->submit($cashReceipt, $request->validated(), $request->user()), $request->user());
    }

    public function submitPayment(StoreCashPaymentRequest $request, CashPayment $cashPayment): JsonResponse
    {
        return $this->respond($this->edits->submit($cashPayment, $request->validated(), $request->user()), $request->user());
    }

    public function submitTransfer(StoreCashTransferRequest $request, CashTransfer $cashTransfer): JsonResponse
    {
        return $this->respond($this->edits->submit($cashTransfer, $request->validated(), $request->user()), $request->user());
    }

    private function respond(EntryEditRequest $editRequest, User $user): JsonResponse
    {
        return response()->json(['data' => $this->item($editRequest->fresh(['requester:id,name', 'granter:id,name', 'submitter:id,name', 'entry']), $user)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(EntryEditRequest $request, User $user): array
    {
        /** @var CashReceipt|CashPayment|CashTransfer $entry */
        $entry = $request->entry;
        $type = (string) array_search($entry::class, ApprovalQueue::TYPES, true);
        $superAdmin = $user->role === UserRole::SuperAdmin;
        $team = $user->hasRole(...UserRole::accountsTeam());

        $cancel = $request->isCancel();

        return [
            'id' => $request->id,
            'kind' => $request->kind,
            'status' => $request->status->value,
            'status_label' => $request->statusLabel(),
            'reason' => $request->reason,
            'requested_by' => $request->requester?->name,
            'requested_at' => $request->requested_at?->toIso8601String(),
            'granted_by' => $request->granter?->name,
            'granted_at' => $request->granted_at?->toIso8601String(),
            'submitted_by' => $request->submitter?->name,
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'return_reason' => $request->return_reason,
            'decline_reason' => $request->decline_reason,
            'decided_by' => $request->decider?->name,
            'decided_at' => $request->decided_at?->toIso8601String(),
            'entry' => [
                ...ApprovalQueue::describe($type, $entry),
                'id' => $entry->id,
                'date' => $entry->date->format('Y-m-d'),
                'amount' => (float) $entry->amount,
                'note' => $entry->note,
            ],
            'changes' => match ($request->status) {
                EditRequestStatus::Submitted => $this->edits->differences($entry, $request->changes ?? []),
                // What the approved edit changed, as saved when it was approved.
                EditRequestStatus::Approved => $request->applied_changes ?? [],
                default => [],
            },
            'can' => [
                'grant' => $superAdmin && ! $cancel && $request->status === EditRequestStatus::Requested,
                'decline' => $superAdmin && $request->isOpen(),
                // An edit: its saved draft. A cancel: the request itself (no draft).
                'approve' => $superAdmin && ($cancel
                    ? $request->status === EditRequestStatus::Requested
                    : $request->status === EditRequestStatus::Submitted),
                'send_back' => $superAdmin && ! $cancel && $request->status === EditRequestStatus::Submitted,
                'edit' => $team && ! $cancel && $request->status === EditRequestStatus::Granted,
            ],
        ];
    }
}

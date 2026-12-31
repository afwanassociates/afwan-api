<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\ApprovalStatus;
use App\Enums\EditRequestStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\EntryEditRequest;
use App\Models\User;
use App\Services\ApprovalService;
use App\Support\ApprovalQueue;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Approval of accounts entries (Prepared → Approved): the queue, the count for
 * the menu badge, and the approve / return actions. The accounts head approves
 * the accounts staff's entries; the super admin sees and approves only the ones
 * an accounts head prepared or edited; admins see every entry but only look; the
 * accounts staff see only what they prepared ("My entries"), to fix the returned ones.
 */
class ApprovalController extends Controller
{
    public function __construct(private readonly ApprovalService $approvals) {}

    /**
     * GET /approvals?status=pending|rejected&type=cash-receipts|… — every
     * entry of that status, oldest first.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeTeam($request);

        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([ApprovalStatus::Pending->value, ApprovalStatus::Rejected->value, ApprovalStatus::Cancelled->value])],
            'type' => ['sometimes', 'nullable', Rule::in(array_keys(ApprovalQueue::TYPES))],
        ]);

        $status = ApprovalStatus::from($filters['status'] ?? ApprovalStatus::Pending->value);

        // Cancelled entries: every one, for the super admin, the accounts head and admins.
        if ($status === ApprovalStatus::Cancelled) {
            abort_unless($this->onlyMine($request) === null, 403);

            return response()->json([
                'data' => ApprovalQueue::items($status, $filters['type'] ?? null, $request->user()),
            ]);
        }

        return response()->json([
            'data' => ApprovalQueue::items($status, $filters['type'] ?? null, $request->user(), $this->onlyMine($request), $this->byHead($request->user())),
        ]);
    }

    /**
     * GET /approvals/summary — for the menu badge: entries waiting (everyone's
     * for an approver, one's own for the accounts team) and one's own returned.
     */
    public function summary(Request $request): JsonResponse
    {
        $this->authorizeTeam($request);
        $user = $request->user();

        return response()->json(['data' => [
            // What waits for this user's decision: the staff's entries for the accounts head, the
            // accounts heads' entries for the super admin; for the rest their own pending ones.
            'pending' => match (true) {
                $user->role === UserRole::SuperAdmin => ApprovalQueue::count(ApprovalStatus::Pending, null, true),
                Permissions::allows($user, 'accounts.approve') => ApprovalQueue::count(ApprovalStatus::Pending, null, false),
                default => ApprovalQueue::count(ApprovalStatus::Pending, $this->onlyMine($request)),
            },
            'returned_mine' => ApprovalQueue::count(ApprovalStatus::Rejected, $user),
            'is_approver' => $this->isApprover($user),
            // Edit requests of approved cash entries: waiting for the super admin's yes, allowed
            // and not edited yet, and edited drafts waiting for approval.
            'edit_requested' => $requested = EntryEditRequest::query()->where('status', EditRequestStatus::Requested->value)->count(),
            'edit_allowed' => $allowed = EntryEditRequest::query()->where('status', EditRequestStatus::Granted->value)->count(),
            'edit_submitted' => $submitted = EntryEditRequest::query()->where('status', EditRequestStatus::Submitted->value)->count(),
            // For the menu badge: what waits for this user (the super admin decides, the team edits).
            'edit_todo' => match (true) {
                $user->role === UserRole::SuperAdmin => $requested + $submitted,
                $user->hasRole(...UserRole::accountsTeam()) => $allowed,
                default => 0,
            },
            'is_super_admin' => $user->role === UserRole::SuperAdmin,
        ]]);
    }

    public function approve(Request $request, string $type, int $id): JsonResponse
    {
        $entry = ApprovalQueue::find($type, $id) ?? abort(404);
        Gate::authorize('approve', $entry);

        $entry = $this->approvals->approve($entry, $request->user());

        return response()->json(['data' => ['status' => $entry->status->value, 'status_label' => $entry->status->label()]]);
    }

    /**
     * POST /approvals/{type}/{id}/return — back to the preparer, with a reason.
     */
    public function sendBack(Request $request, string $type, int $id): JsonResponse
    {
        $entry = ApprovalQueue::find($type, $id) ?? abort(404);
        Gate::authorize('sendBack', $entry);

        $reason = $request->validate(
            ['reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Write why it is returned, so the preparer can fix it.'],
        )['reason'];

        $entry = $this->approvals->sendBack($entry, $request->user(), trim($reason));

        return response()->json(['data' => ['status' => $entry->status->value, 'status_label' => $entry->status->label()]]);
    }

    /**
     * The accounts staff see only what they prepared; the approvers and admins see everyone's.
     */
    private function onlyMine(Request $request): ?User
    {
        $user = $request->user();

        return $this->isApprover($user) || $user->role === UserRole::Admin ? null : $user;
    }

    /** The super admin's queue holds only the entries an accounts head prepared or edited. */
    private function byHead(User $user): ?bool
    {
        return $user->role === UserRole::SuperAdmin ? true : null;
    }

    /** The accounts head (accounts.approve) and the super admin (the accounts heads' entries). */
    private function isApprover(User $user): bool
    {
        return $user->role === UserRole::SuperAdmin || Permissions::allows($user, 'accounts.approve');
    }

    /**
     * The accounts team (their own entries), the approvers and the admins (to look).
     */
    private function authorizeTeam(Request $request): void
    {
        abort_unless($request->user()->hasRole(...UserRole::accountsTeam(), ...UserRole::approvers())
            || Permissions::allows($request->user(), 'accounts.approve'), 403);
    }
}

<?php

namespace App\Policies;

use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\Permissions;

/**
 * Data entry assigns (and changes) a passport's recruitment agent; the operations head
 * approves it or returns it for correction (never one they made); the accounts
 * head decides whether a changed passport still counts for the old agent.
 */
class PassportAgentAssignmentPolicy
{
    public function assign(User $user, PassportEntry $passport): bool
    {
        return Permissions::allows($user, 'agents.assign') && ! $passport->isReturned();
    }

    /**
     * The Agent Approvals list.
     */
    public function viewApprovals(User $user): bool
    {
        return Permissions::allows($user, 'agents.approvals');
    }

    public function approve(User $user, PassportAgentAssignment $assignment): bool
    {
        return $this->viewApprovals($user) && $assignment->assigned_by !== $user->id;
    }

    /**
     * Undo the approval of the passport's agent (back to waiting for approval).
     */
    public function undoApproval(User $user, PassportEntry $passport): bool
    {
        return Permissions::allows($user, 'agents.undo_approval') && ! $passport->isReturned();
    }

    /**
     * Data entry asks to undo the passport's approved agent (the operations head decides).
     */
    public function requestUndo(User $user, PassportEntry $passport): bool
    {
        return Permissions::allows($user, 'agents.request_undo') && ! $passport->isReturned();
    }

    /**
     * Approve or reject an undo request: never one the user asked for.
     */
    public function decideUndo(User $user, PassportAgentAssignment $assignment): bool
    {
        return $this->viewApprovals($user) && $assignment->undo_requested_by !== $user->id;
    }

    /**
     * The Agent Changes list and its Yes / No.
     */
    public function decide(User $user): bool
    {
        return Permissions::allows($user, 'agents.changes');
    }
}

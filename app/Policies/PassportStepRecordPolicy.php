<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\PassportEntry;
use App\Models\PassportStepRecord;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Workflow;

/**
 * The passport team records steps; data entry edits its own records until a
 * later step has records. Only the operations head edits any record and undoes
 * (the Online mark, BMET actions, the flight booking and confirmation). Nobody
 * deletes a step record. The step order itself (and the block on returned
 * passports) is enforced by App\Services\WorkflowService.
 */
class PassportStepRecordPolicy
{
    public function __construct(protected Workflow $workflow) {}

    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::passportTeam());
    }

    /**
     * Read the step work lists (accounts too, read only).
     */
    public function viewList(User $user): bool
    {
        return $user->hasRole(UserRole::DataEntry, UserRole::OperationHead, UserRole::Accounts, UserRole::AccountsHead, UserRole::Admin, UserRole::SuperAdmin);
    }

    /** Record step actions (Settings → Permissions; the passport team by default). */
    public function create(User $user, PassportEntry $passport): bool
    {
        return Permissions::allows($user, 'steps.record');
    }

    /**
     * Load passportEntry to avoid a query.
     */
    public function update(User $user, PassportStepRecord $record): bool
    {
        return Permissions::allows($user, 'steps.edit_any')
            || ($user->hasRole(UserRole::DataEntry)
                && $record->created_by === $user->id
                && $record->passportEntry !== null
                && ! $this->workflow->hasRecordsAfter($record->passportEntry, $record->step_key));
    }

    /**
     * Step records are never deleted, by anyone.
     */
    public function delete(User $user, PassportStepRecord $record): bool
    {
        return false;
    }

    /**
     * Undo a step: clear the Online mark, a BMET action, the flight booking or
     * the flight confirmation (the operations head only).
     */
    public function undo(User $user): bool
    {
        return Permissions::allows($user, 'steps.undo');
    }
}

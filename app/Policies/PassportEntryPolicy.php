<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Workflow;

/**
 * The passport team (data entry and the operations head) views and creates
 * entries; data entry edits its own. Only the operations head edits any entry
 * and returns a passport to its owner (or undoes that). Nobody deletes a
 * passport. Admins see passports only through the read-only reports.
 */
class PassportEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::passportTeam());
    }

    /**
     * Read the All Passports overview (accounts included, read only).
     */
    public function viewOverview(User $user): bool
    {
        return $user->hasRole(UserRole::DataEntry, UserRole::OperationHead, UserRole::Accounts, UserRole::AccountsHead, UserRole::Admin, UserRole::SuperAdmin);
    }

    public function view(User $user, PassportEntry $entry): bool
    {
        return $this->viewAny($user);
    }

    /** Add Passport (Settings → Permissions; the passport team by default). */
    public function create(User $user): bool
    {
        return Permissions::allows($user, 'flow.add_passport');
    }

    /**
     * Edit the passport's details. Data entry: their own passports, only until the medical slip
     * (while it is on the Passport Entry list). After that only the operations head edits it, to
     * fix a mistake, at any stage.
     */
    public function update(User $user, PassportEntry $entry): bool
    {
        if (Permissions::allows($user, 'passport.edit_any')) {
            return true;
        }

        return $user->hasRole(UserRole::DataEntry)
            && $entry->created_by === $user->id
            && $entry->medical_slip_date === null;
    }

    /**
     * Save the medical slip (date and centre) of any passport.
     */
    public function updateMedicalSlip(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'medical.slip');
    }

    /**
     * Set the medical date of any passport (the result lock is checked in
     * App\Services\MedicalService).
     */
    public function updateMedicalDate(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'medical.result');
    }

    /**
     * View or download the scan copy of any passport.
     */
    public function viewScan(User $user, PassportEntry $entry): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Upload or replace the scan copy of any passport.
     */
    public function uploadScan(User $user, PassportEntry $entry): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Mark any fit passport Online (the medical and Calling rules
     * are checked in App\Services\WorkflowService).
     */
    public function updateEntryMode(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'steps.mark_online');
    }

    /**
     * Passports are never deleted, by anyone: a passport handed back is returned instead.
     */
    public function delete(User $user, PassportEntry $entry): bool
    {
        return false;
    }

    /**
     * Return the passport to its owner, at any step until the flight is
     * confirmed (the operations head).
     */
    public function returnPassport(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'passport.return')
            && ! $entry->isReturned()
            && $entry->current_stage !== Workflow::COMPLETED;
    }

    /**
     * Return (or undo the return of) many passports at once: the people who return a single
     * one; each passport is then checked with returnPassport / undoReturn.
     */
    public function returnAny(User $user): bool
    {
        return Permissions::allows($user, 'passport.return');
    }

    /**
     * Undo the return: the passport goes back to the step it was at (the operations head).
     */
    public function undoReturn(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'passport.undo_return') && $entry->isReturned();
    }

    /**
     * Cancel the current medical result, back to Medical → Pending (the operations head),
     * until Calling starts.
     */
    public function cancelMedicalResult(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'medical.cancel_result')
            && ! $entry->isReturned()
            && $entry->current_medical_id !== null
            && ! $entry->hasStepRecords();
    }

    /**
     * Undo Calling or Visa (the operations head).
     */
    public function undoStep(User $user, PassportEntry $entry): bool
    {
        return Permissions::allows($user, 'steps.undo') && ! $entry->isReturned();
    }

    /**
     * Read the Returned Passports list (every staff role, read only).
     */
    public function viewReturned(User $user): bool
    {
        return $this->viewOverview($user);
    }
}

<?php

namespace App\Services;

use App\Enums\AgentAssignmentStatus;
use App\Enums\AgentCountDecision;
use App\Models\PassportActivity;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use App\Support\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every recruitment agent assignment write goes through here.
 *
 *   data entry assigns (or changes) the agent   → pending
 *   the operations head approves                → approved (the current agent)
 *                       or returns for correction → returned (kept in the history)
 *
 * Approving a change ends the old agent's assignment and asks the accounts head
 * whether the passport still counts for the old agent (count_decision waiting).
 *   the operations head undoes an approval      → pending again (approve or return it)
 *   data entry asks to undo an approved agent   → undo requested (still approved)
 *     the operations head approves the undo     → removed: back to Waiting for Agent
 *                       or rejects it            → the request is cleared
 *
 * Nothing is ever deleted.
 */
class AgentAssignmentService
{
    /**
     * Send an assignment (or a change of agent) for approval.
     *
     * @param  array{recruitment_agent_id: int, assigned_date: string, remark?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function assign(PassportEntry $passport, array $data, User $user, bool $firstOnly = false): PassportAgentAssignment
    {
        return DB::transaction(function () use ($passport, $data, $user, $firstOnly) {
            $locked = PassportEntry::query()->lockForUpdate()->findOrFail($passport->id);

            if ($locked->isReturned()) {
                $this->fail('recruitment_agent_id', 'This passport is returned to its owner.');
            }

            $pending = PassportAgentAssignment::query()
                ->where('passport_entry_id', $locked->id)
                ->where('status', AgentAssignmentStatus::Pending->value)
                ->exists();
            if ($pending) {
                $this->fail('recruitment_agent_id', 'An agent is already waiting for approval on this passport.');
            }

            $agent = RecruitmentAgent::query()->find($data['recruitment_agent_id']);
            if (! $agent || ! $agent->is_active) {
                $this->fail('recruitment_agent_id', 'Choose an active recruitment agent.');
            }

            $date = $data['assigned_date'];
            if ($date > LocalDate::today()->toDateString()) {
                $this->fail('assigned_date', 'The assigned date cannot be in the future.');
            }
            if ($date < $locked->passport_received_date->toDateString()) {
                $this->fail('assigned_date', 'The assigned date cannot be before the passport was received.');
            }

            $current = PassportAgentAssignment::query()
                ->where('passport_entry_id', $locked->id)
                ->current()
                ->first();
            $remark = $data['remark'] ?? null;

            if ($current) {
                if ($current->undo_requested_at !== null) {
                    $this->fail('recruitment_agent_id', 'An undo of this agent is waiting for the Operations Head.');
                }
                if ($firstOnly) {
                    $this->fail('recruitment_agent_id', 'This passport already has an agent. Use Change agent on the passport.');
                }
                if ($current->recruitment_agent_id === $agent->id) {
                    $this->fail('recruitment_agent_id', 'This passport is already with this agent.');
                }
                if ($remark === null || $remark === '') {
                    $this->fail('remark', 'Enter the reason for changing the agent.');
                }
                if ($date < $current->assigned_date->toDateString()) {
                    $this->fail('assigned_date', 'The new agent\'s date cannot be before the current agent\'s date ('.$current->assigned_date->format('d/m/Y').').');
                }
            }

            $assignment = PassportAgentAssignment::query()->create([
                'passport_entry_id' => $locked->id,
                'recruitment_agent_id' => $agent->id,
                'assigned_date' => $date,
                'remark' => $remark,
                'status' => AgentAssignmentStatus::Pending,
                'assigned_by' => $user->id,
            ]);
            $this->log($assignment, $current ? 'agent_change' : 'agent_assign', $current ? 'Agent change sent for approval' : 'Agent assigned (waiting for approval)', $user, $remark);

            return $assignment;
        });
    }

    /**
     * Approve a pending assignment: it becomes the current agent. A change ends
     * the old agent's assignment, which then waits for the accounts head.
     *
     * @throws ValidationException
     */
    public function approve(PassportAgentAssignment $assignment, User $user): PassportAgentAssignment
    {
        return DB::transaction(function () use ($assignment, $user) {
            PassportEntry::query()->lockForUpdate()->findOrFail($assignment->passport_entry_id);
            $locked = $this->lockedPending($assignment, $user);

            $old = PassportAgentAssignment::query()
                ->where('passport_entry_id', $locked->passport_entry_id)
                ->current()
                ->first();

            $locked->forceFill([
                'status' => AgentAssignmentStatus::Approved,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();

            if ($old) {
                $old->forceFill([
                    'replaced_by_id' => $locked->id,
                    'ended_date' => $locked->assigned_date,
                    'count_decision' => AgentCountDecision::Waiting,
                ])->save();
            }
            $this->log($locked, 'agent_approve', 'Agent approved', $user);

            return $locked;
        });
    }

    /**
     * Why the passport's current agent approval can't be undone now, or null when it can.
     * The first agent only until the medical slip is issued (every step after that needs an
     * approved agent); an agent change until the accounts head has decided about the old agent.
     */
    public function undoApprovalBlocker(PassportEntry $passport, ?PassportAgentAssignment $current): ?string
    {
        if ($current === null || ! $current->isCurrent()) {
            return 'This passport has no approved agent.';
        }
        if ($passport->isReturned()) {
            return 'This passport is returned to its owner.';
        }

        $old = PassportAgentAssignment::query()->where('replaced_by_id', $current->id)->first();
        if ($old === null) {
            return $passport->medical_slip_date !== null
                ? 'The medical slip is already issued with this agent. Change the agent instead.'
                : null;
        }

        return $old->count_decision !== AgentCountDecision::Waiting
            ? 'The accounts head has already decided about the previous agent. Change the agent instead.'
            : null;
    }

    /**
     * Undo the approval of the passport's current agent: it goes back to "waiting for
     * approval" (the operations head approves it again or returns it for correction). An
     * agent change gives the passport back to the previous agent until then.
     *
     * @throws ValidationException
     */
    public function undoApproval(PassportEntry $passport, User $user): PassportAgentAssignment
    {
        return DB::transaction(function () use ($passport, $user) {
            $locked = PassportEntry::query()->lockForUpdate()->findOrFail($passport->id);
            $current = PassportAgentAssignment::query()
                ->where('passport_entry_id', $locked->id)
                ->current()
                ->lockForUpdate()
                ->first();

            if ($reason = $this->undoApprovalBlocker($locked, $current)) {
                $this->fail('assignment', $reason);
            }

            PassportAgentAssignment::query()->where('replaced_by_id', $current->id)->update([
                'replaced_by_id' => null,
                'ended_date' => null,
                'count_decision' => null,
            ]);

            $current->forceFill([
                'status' => AgentAssignmentStatus::Pending,
                'approved_by' => null,
                'approved_at' => null,
                'approval_undone_by' => $user->id,
                'approval_undone_at' => now(),
                // A waiting undo request goes with the approval.
                'undo_requested_by' => null,
                'undo_requested_at' => null,
                'undo_reason' => null,
            ])->save();
            $this->log($current, 'agent_approve_undo', 'Agent approval undone (waiting for approval)', $user);

            return $current;
        });
    }

    /**
     * Why data entry can't ask to undo the passport's approved agent now, or null when it can:
     * only a first agent (not a change), before the medical slip, one request at a time.
     */
    public function undoRequestBlocker(PassportEntry $passport, ?PassportAgentAssignment $current): ?string
    {
        if ($current === null || ! $current->isCurrent()) {
            return 'This passport has no approved agent.';
        }
        if ($passport->isReturned()) {
            return 'This passport is returned to its owner.';
        }
        if ($current->undo_requested_at !== null) {
            return 'An undo of this agent is already waiting for the Operations Head.';
        }

        return $this->undoBlocker($passport, $current);
    }

    /**
     * Data entry asks to undo the passport's approved agent (reason required). The agent stays
     * approved until the operations head approves the undo; the medical slip and a change of
     * agent wait until then.
     *
     * @throws ValidationException
     */
    public function requestUndo(PassportEntry $passport, string $reason, User $user): PassportAgentAssignment
    {
        return DB::transaction(function () use ($passport, $reason, $user) {
            $locked = PassportEntry::query()->lockForUpdate()->findOrFail($passport->id);
            $current = PassportAgentAssignment::query()
                ->where('passport_entry_id', $locked->id)
                ->current()
                ->lockForUpdate()
                ->first();

            if ($blocker = $this->undoRequestBlocker($locked, $current)) {
                $this->fail('assignment', $blocker);
            }

            $current->forceFill([
                'undo_requested_by' => $user->id,
                'undo_requested_at' => now(),
                'undo_reason' => $reason,
            ])->save();
            $this->log($current, 'agent_undo_request', 'Agent undo requested (waiting for approval)', $user, $reason);

            return $current;
        });
    }

    /**
     * The operations head approves an undo request: the assignment is removed and the passport
     * goes back to Waiting for Agent (data entry assigns an agent again). Never one they asked for.
     *
     * @throws ValidationException
     */
    public function approveUndo(PassportAgentAssignment $assignment, User $user): PassportAgentAssignment
    {
        return DB::transaction(function () use ($assignment, $user) {
            $passport = PassportEntry::query()->lockForUpdate()->findOrFail($assignment->passport_entry_id);
            $locked = $this->lockedUndoRequest($assignment, $user);

            if ($blocker = $this->undoBlocker($passport, $locked)) {
                $this->fail('assignment', $blocker);
            }

            $locked->forceFill([
                'status' => AgentAssignmentStatus::Removed,
                'removed_by' => $user->id,
                'removed_at' => now(),
            ])->save();
            $this->log($locked, 'agent_undo_approve', 'Agent undo approved (back to waiting for agent)', $user);

            return $locked;
        });
    }

    /**
     * The operations head rejects an undo request (reason required): the agent stays approved.
     *
     * @throws ValidationException
     */
    public function rejectUndo(PassportAgentAssignment $assignment, User $user, string $reason): PassportAgentAssignment
    {
        return DB::transaction(function () use ($assignment, $user, $reason) {
            $locked = $this->lockedUndoRequest($assignment, $user);

            $locked->forceFill([
                'undo_requested_by' => null,
                'undo_requested_at' => null,
                'undo_reason' => null,
            ])->save();
            $this->log($locked, 'agent_undo_reject', 'Agent undo rejected (agent stays)', $user, $reason);

            return $locked;
        });
    }

    /**
     * What stops removing the approved agent now (both the request and its approval): the
     * medical slip issued, a step record, or the agent replaced another one.
     */
    private function undoBlocker(PassportEntry $passport, PassportAgentAssignment $current): ?string
    {
        if ($passport->medical_slip_date !== null || $passport->hasStepRecords()) {
            return 'The medical slip is already issued with this agent. Change the agent instead.';
        }
        if (PassportAgentAssignment::query()->where('replaced_by_id', $current->id)->exists()) {
            return 'This agent replaced another one. Change the agent instead.';
        }

        return null;
    }

    /**
     * @throws ValidationException
     */
    private function lockedUndoRequest(PassportAgentAssignment $assignment, User $user): PassportAgentAssignment
    {
        $locked = PassportAgentAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

        if (! $locked->isCurrent() || $locked->undo_requested_at === null) {
            $this->fail('assignment', 'This undo request is not waiting for approval any more.');
        }
        if ($locked->undo_requested_by === $user->id) {
            $this->fail('assignment', 'You cannot approve or reject an undo you asked for yourself.');
        }

        return $locked;
    }

    /**
     * Return a pending assignment to data entry for correction (reason required).
     *
     * @throws ValidationException
     */
    public function sendBack(PassportAgentAssignment $assignment, User $user, string $reason): PassportAgentAssignment
    {
        return DB::transaction(function () use ($assignment, $user, $reason) {
            $locked = $this->lockedPending($assignment, $user);

            $locked->forceFill([
                'status' => AgentAssignmentStatus::Returned,
                'returned_by' => $user->id,
                'returned_at' => now(),
                'return_reason' => $reason,
            ])->save();
            $this->log($locked, 'agent_return', 'Agent returned for correction', $user, $reason);

            return $locked;
        });
    }

    /**
     * The accounts head's answer for a replaced assignment: does the passport
     * still count (is paid) for the old agent? Can be changed later.
     *
     * @throws ValidationException
     */
    public function decide(PassportAgentAssignment $assignment, bool $counts, ?string $note, User $user): PassportAgentAssignment
    {
        return DB::transaction(function () use ($assignment, $counts, $note, $user) {
            $locked = PassportAgentAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

            if ($locked->count_decision === null) {
                $this->fail('decision', 'Only an agent that was changed needs this decision.');
            }

            $locked->forceFill([
                'count_decision' => $counts ? AgentCountDecision::Yes : AgentCountDecision::No,
                'decision_note' => $note,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ])->save();

            return $locked;
        });
    }

    /**
     * Run one action for many ids, skipping (with the reason) those that fail.
     *
     * @param  list<int>  $ids
     * @param  callable(int): array<string, mixed>  $apply  returns the row of an updated id
     * @return array{updated: list<array<string, mixed>>, skipped: list<array<string, mixed>>}
     */
    public function bulk(array $ids, callable $apply, callable $describe): array
    {
        $updated = [];
        $skipped = [];

        foreach (array_values(array_unique($ids)) as $id) {
            try {
                $updated[] = $apply($id);
            } catch (ValidationException $e) {
                $skipped[] = [...$describe($id), 'reason' => collect($e->errors())->flatten()->first() ?? $e->getMessage()];
            }
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * The assignment's action in the passport history.
     */
    private function log(PassportAgentAssignment $assignment, string $action, string $title, User $user, ?string $remarks = null): void
    {
        $agent = $assignment->agent()->first();

        PassportActivity::record($assignment->passport_entry_id, 'passport', $action, $title, [
            ['label' => 'Agent', 'value' => $agent?->name],
            ['label' => 'RL number', 'value' => $agent?->rl_number],
            ['label' => 'Assigned date', 'value' => $assignment->assigned_date?->toDateString(), 'type' => 'date'],
        ], $user, $remarks);
    }

    /**
     * @throws ValidationException
     */
    private function lockedPending(PassportAgentAssignment $assignment, User $user): PassportAgentAssignment
    {
        $locked = PassportAgentAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

        if ($locked->status !== AgentAssignmentStatus::Pending) {
            $this->fail('assignment', 'This agent assignment is not waiting for approval any more.');
        }
        if ($locked->assigned_by === $user->id) {
            $this->fail('assignment', 'You cannot approve or return an agent assignment you made yourself.');
        }

        return $locked;
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}

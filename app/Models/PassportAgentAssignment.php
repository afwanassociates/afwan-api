<?php

namespace App\Models;

use App\Enums\AgentAssignmentStatus;
use App\Enums\AgentCountDecision;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One assignment of a passport to a recruitment agent. Rows are never deleted: a
 * returned one, a replaced one and the current one all stay in the history.
 * Every write goes through App\Services\AgentAssignmentService.
 *
 * The current agent is the approved row not replaced by a later one.
 */
class PassportAgentAssignment extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected static function booted(): void
    {
        // Undone, moved, returned for correction or put in a final group: its not-final group
        // goes once nothing of it is with the agent (user, 2026-12-27).
        static::updated(function (self $assignment) {
            if ($assignment->wasChanged(['status', 'replaced_by_id', 'agent_group_id'])) {
                AgentGroup::pruneIfEmpty($assignment->getOriginal('agent_group_id'), $assignment->agent_group_id);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'assigned_date' => 'date',
            'ended_date' => 'date',
            'status' => AgentAssignmentStatus::class,
            'count_decision' => AgentCountDecision::class,
            'approved_at' => 'datetime',
            'approval_undone_at' => 'datetime',
            'undo_requested_at' => 'datetime',
            'removed_at' => 'datetime',
            'returned_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function isCurrent(): bool
    {
        return $this->status === AgentAssignmentStatus::Approved && $this->replaced_by_id === null;
    }

    /**
     * Approved rows not replaced: each passport's current agent.
     *
     * @param  Builder<PassportAgentAssignment>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->where('status', AgentAssignmentStatus::Approved->value)->whereNull('replaced_by_id');
    }

    /**
     * Passports still with the agent of a group (user, 2026-12-26): sent (waiting for approval
     * or approved), not moved to another agent, the passport not returned to its owner. Undone
     * and returned-for-correction ones are left out.
     *
     * @param  Builder<PassportAgentAssignment>  $query
     */
    #[Scope]
    protected function withAgent(Builder $query): void
    {
        $query->whereIn('status', [AgentAssignmentStatus::Pending->value, AgentAssignmentStatus::Approved->value])
            ->whereNull('replaced_by_id')
            ->whereHas('passportEntry', fn (Builder $q) => $q->whereNull('current_return_id'));
    }

    /**
     * Rows that count for their agent, before the passport check (returned or
     * unfit passports never count): the current one, or a replaced one the
     * accounts head said Yes to.
     *
     * @param  Builder<PassportAgentAssignment>  $query
     */
    #[Scope]
    protected function countable(Builder $query): void
    {
        $query->where('status', AgentAssignmentStatus::Approved->value)
            ->where(fn (Builder $q) => $q->whereNull('replaced_by_id')
                ->orWhere('count_decision', AgentCountDecision::Yes->value));
    }

    /**
     * @return BelongsTo<PassportEntry, $this>
     */
    public function passportEntry(): BelongsTo
    {
        return $this->belongsTo(PassportEntry::class);
    }

    /**
     * @return BelongsTo<RecruitmentAgent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(RecruitmentAgent::class, 'recruitment_agent_id');
    }

    /**
     * @return BelongsTo<PassportAgentAssignment, $this>
     */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvalUndoer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_undone_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function undoRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undo_requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The medical group it was sent in, or its final group once the slip is saved.
     *
     * @return BelongsTo<AgentGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AgentGroup::class, 'agent_group_id');
    }
}

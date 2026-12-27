<?php

namespace App\Support;

use App\Enums\AgentAssignmentStatus;
use App\Models\PassportAgentAssignment;

/**
 * Where each passport of a processing agent group is now (user, 2026-12-26): a group of 99 sent
 * for medical splits up: some get the medical slip, some come back to the office, some are
 * returned to their owners. One status per passport, in this order (the first that fits). The
 * last three are still with the agent.
 */
final class AgentGroupStatus
{
    /** @var array<string, string> key => label, in the order shown */
    public const LABELS = [
        'returned' => 'Returned to owner',
        'back_to_office' => 'Back to office',
        'moved' => 'Moved to another agent',
        'correction' => 'Returned for correction',
        'undo_waiting' => 'Back to office · waiting approval',
        'slip_issued' => 'Medical slip issued',
        'agent_approval' => 'Agent waiting approval',
        'waiting_slip' => 'Waiting for medical slip',
    ];

    /** Still with the agent (the group's count and print view). */
    public const WITH_AGENT = ['undo_waiting', 'slip_issued', 'agent_approval', 'waiting_slip'];

    /**
     * The passport's status in this group. Needs the assignment's passportEntry loaded.
     */
    public static function of(PassportAgentAssignment $assignment): string
    {
        $passport = $assignment->passportEntry;

        return match (true) {
            $passport?->current_return_id !== null => 'returned',
            $assignment->status === AgentAssignmentStatus::Removed => 'back_to_office',
            $assignment->replaced_by_id !== null => 'moved',
            $assignment->status === AgentAssignmentStatus::Returned => 'correction',
            $assignment->undo_requested_at !== null => 'undo_waiting',
            $passport?->medical_slip_date !== null => 'slip_issued',
            $assignment->status === AgentAssignmentStatus::Pending => 'agent_approval',
            default => 'waiting_slip',
        };
    }
}

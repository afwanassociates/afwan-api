<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use App\Services\AgentAssignmentService;
use App\Support\AgentGroupStatus;
use App\Support\Workflow;
use Illuminate\Http\JsonResponse;

/**
 * Processing agent groups (the passport team): the list of every group, newest first, to
 * reprint an old medical list, and one group's medical list for its print view. Nothing of a
 * group is edited (user, 2026-12-14). Both count and list only the passports still with the
 * agent; undone, returned-for-correction, moved and returned-to-owner ones are left out
 * (user, 2026-12-26).
 */
class AgentGroupController extends Controller
{
    public function index(): JsonResponse
    {
        $groups = AgentGroup::query()
            ->with(['agent', 'creator:id,name'])
            // Passports still with the agent, and every one ever sent in the group (user, 2026-12-26).
            ->withCount(['assignments as with_agent_count' => fn ($q) => $q->withAgent(), 'assignments as sent_count'])
            ->orderByDesc('id')
            ->get();

        // Where each group's passports are now, counted per status (user, 2026-12-26).
        $rowsByGroup = PassportAgentAssignment::query()
            ->whereIn('agent_group_id', $groups->pluck('id'))
            ->with('passportEntry:id,current_return_id,medical_slip_date')
            ->get()
            ->groupBy('agent_group_id');
        $breakdowns = $rowsByGroup
            ->map(fn ($rows) => self::breakdown($rows->map(fn (PassportAgentAssignment $a) => AgentGroupStatus::of($a))->countBy()->all()));
        // A final group's passports may have different slip dates (user, 2026-12-27): first and last.
        $slipDates = $rowsByGroup->map(fn ($rows) => $rows->map(fn (PassportAgentAssignment $a) => $a->passportEntry?->medical_slip_date?->toDateString())->filter()->sort()->values());

        $groups = $groups
            ->map(fn (AgentGroup $g) => [
                'id' => $g->id,
                'group_no' => $g->group_no,
                'name' => $g->name,
                // Made when the medical slip date was saved; assigned_date is then the slip date.
                'is_final' => $g->is_final,
                'assigned_date' => $g->assigned_date->toDateString(),
                'agent' => $g->agent ? [
                    'id' => $g->agent->id,
                    'code' => $g->agent->code,
                    'name' => $g->agent->name,
                    'rl_number' => $g->agent->rl_number,
                ] : null,
                'slip_date_from' => $g->is_final ? $slipDates->get($g->id)?->first() : null,
                'slip_date_to' => $g->is_final ? $slipDates->get($g->id)?->last() : null,
                'passports_count' => $g->with_agent_count,
                'sent_count' => $g->sent_count,
                'breakdown' => $breakdowns->get($g->id, []),
                'created_by' => $g->creator?->name,
                'created_at' => $g->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $groups]);
    }

    public function show(AgentGroup $agentGroup): JsonResponse
    {
        $agentGroup->load(['agent', 'creator:id,name']);

        // Only the passports still with the agent (user, 2026-12-26).
        $passports = $agentGroup->assignments()
            ->withAgent()
            ->with(['passportEntry' => fn ($q) => $q->with(['reference:id,name,code', 'company', 'currentMedical', 'stepRecords'])])
            ->get()
            ->filter(fn (PassportAgentAssignment $a) => $a->passportEntry !== null)
            ->sortBy(fn (PassportAgentAssignment $a) => $a->passportEntry->entry_no)
            ->values()
            ->map(fn (PassportAgentAssignment $a) => [
                'id' => $a->passportEntry->id,
                'entry_no' => $a->passportEntry->entry_no,
                'passport_name' => $a->passportEntry->passport_name,
                'passport_number' => $a->passportEntry->passport_number,
                'date_of_birth' => $a->passportEntry->date_of_birth?->toDateString(),
                'expiry_date' => $a->passportEntry->passport_expiry_date?->toDateString(),
                'company' => $a->passportEntry->company?->name,
                'reference' => $a->passportEntry->reference?->name,
                'received_date' => $a->passportEntry->passport_received_date?->toDateString(),
                'father_name' => $a->passportEntry->father_name,
                'mother_name' => $a->passportEntry->mother_name,
                'address' => $a->passportEntry->permanent_address,
            ]);

        return response()->json(['data' => [
            'id' => $agentGroup->id,
            'group_no' => $agentGroup->group_no,
            'name' => $agentGroup->name,
            'assigned_date' => $agentGroup->assigned_date->toDateString(),
            'agent' => $agentGroup->agent ? [
                'id' => $agentGroup->agent->id,
                'code' => $agentGroup->agent->code,
                'name' => $agentGroup->agent->name,
                'rl_number' => $agentGroup->agent->rl_number,
            ] : null,
            'created_by' => $agentGroup->creator?->name,
            'created_at' => $agentGroup->created_at?->toIso8601String(),
            'passports' => $passports,
        ]]);
    }

    /**
     * The group page (user, 2026-12-26): every passport ever sent in the group with where it is
     * now, and whether data entry may still send it back to the office (an undo request the
     * Operations Head approves, as on Ready for Medical).
     */
    public function passports(AgentGroup $agentGroup, AgentAssignmentService $service): JsonResponse
    {
        $agentGroup->load(['agent', 'creator:id,name']);

        $rows = $agentGroup->assignments()
            ->with(['passportEntry' => fn ($q) => $q->with(['reference:id,name,code', 'company', 'currentMedical', 'stepRecords'])])
            ->get()
            ->filter(fn (PassportAgentAssignment $a) => $a->passportEntry !== null)
            ->sortBy(fn (PassportAgentAssignment $a) => $a->passportEntry->entry_no)
            ->values();

        $workflow = app(Workflow::class);
        $final = $agentGroup->is_final;
        $passports = $rows->map(function (PassportAgentAssignment $a) use ($service, $workflow, $final) {
            $status = AgentGroupStatus::of($a);
            $p = $a->passportEntry;
            // Only a passport still with this agent may be sent back; the service says why not.
            $blocker = in_array($status, ['slip_issued', 'agent_approval', 'waiting_slip'], true)
                ? $service->undoRequestBlocker($p, $a)
                : null;

            return [
                'id' => $p->id,
                'entry_no' => $p->entry_no,
                'passport_name' => $p->passport_name,
                'passport_number' => $p->passport_number,
                'reference' => $p->reference?->name,
                'company' => $p->company?->name,
                'medical_slip_date' => $p->medical_slip_date?->toDateString(),
                'status' => $status,
                'status_label' => AgentGroupStatus::LABELS[$status],
                // The step it is at, returned or not: "Medical: Pending", "Medical fit - mark Online", …
                'latest_status' => $workflow->latestStatus($p, ignoreReturn: true),
                'can_send_back' => ! $final && in_array($status, ['agent_approval', 'waiting_slip'], true) && $blocker === null,
                'send_back_blocker' => $blocker,
            ];
        });

        return response()->json(['data' => [
            'id' => $agentGroup->id,
            'name' => $agentGroup->name,
            'is_final' => $agentGroup->is_final,
            'assigned_date' => $agentGroup->assigned_date->toDateString(),
            'agent' => $agentGroup->agent ? [
                'id' => $agentGroup->agent->id,
                'code' => $agentGroup->agent->code,
                'name' => $agentGroup->agent->name,
                'rl_number' => $agentGroup->agent->rl_number,
            ] : null,
            'created_by' => $agentGroup->creator?->name,
            'breakdown' => self::breakdown($passports->countBy('status')->all()),
            'passports' => $passports,
        ]]);
    }

    /**
     * Delete a not-final group once no passport of it is with the agent (user, 2026-12-27);
     * final groups are never deleted. Its passports' rows stay, without a group.
     */
    public function destroy(AgentGroup $agentGroup): JsonResponse
    {
        abort_if($agentGroup->is_final, 422, 'A final medical group is never deleted.');
        abort_if($agentGroup->assignments()->withAgent()->exists(), 422, 'Passports of this group are still with the agent.');

        AgentGroup::deleteGroup($agentGroup->id);

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * Counts per status in the order shown, with their labels; empty ones left out.
     *
     * @param  array<string, int>  $counts
     * @return list<array{status: string, label: string, count: int}>
     */
    private static function breakdown(array $counts): array
    {
        $out = [];
        foreach (AgentGroupStatus::LABELS as $key => $label) {
            if (($counts[$key] ?? 0) > 0) {
                $out[] = ['status' => $key, 'label' => $label, 'count' => $counts[$key]];
            }
        }

        return $out;
    }
}

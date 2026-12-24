<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use Illuminate\Http\JsonResponse;

/**
 * Processing agent groups (the passport team): the list of every group, newest first, to
 * reprint an old medical list, and one group's medical list for its print view. Nothing of a
 * group is edited (user, 2026-12-14).
 */
class AgentGroupController extends Controller
{
    public function index(): JsonResponse
    {
        $groups = AgentGroup::query()
            ->with(['agent', 'creator:id,name'])
            ->withCount('assignments')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AgentGroup $g) => [
                'id' => $g->id,
                'group_no' => $g->group_no,
                'name' => $g->name,
                'assigned_date' => $g->assigned_date->toDateString(),
                'agent' => $g->agent ? [
                    'id' => $g->agent->id,
                    'code' => $g->agent->code,
                    'name' => $g->agent->name,
                    'rl_number' => $g->agent->rl_number,
                ] : null,
                'passports_count' => $g->assignments_count,
                'created_by' => $g->creator?->name,
                'created_at' => $g->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $groups]);
    }

    public function show(AgentGroup $agentGroup): JsonResponse
    {
        $agentGroup->load(['agent', 'creator:id,name']);

        $passports = $agentGroup->assignments()
            ->with(['passportEntry' => fn ($q) => $q->with(['reference:id,name,code', 'company:id,name'])])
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
}

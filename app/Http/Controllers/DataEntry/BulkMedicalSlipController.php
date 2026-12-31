<?php

namespace App\Http\Controllers\DataEntry;

use App\Http\Controllers\Controller;
use App\Http\Requests\DataEntry\BulkMedicalSlipRequest;
use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Services\MedicalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Add medical slip" for the ticked passports on Ready for Medical (user, 2026-12-27; the
 * single button is gone): a slip date per passport (often the same), and they become one
 * final medical group of their processing agent (Bangladesh_One_Final_1, …): a new one, or
 * (user, 2026-12-31) an existing final group of the same agent, so later slips join it;
 * dated with its first slip date. All of them or
 * none: each must have its approved agent, no slip yet and no undo of the agent waiting.
 */
class BulkMedicalSlipController extends Controller
{
    public function __invoke(BulkMedicalSlipRequest $request, MedicalService $medicals): JsonResponse
    {
        $dates = $request->dates();
        $ids = array_keys($dates);
        $passports = PassportEntry::query()->whereIn('id', $ids)->orderBy('entry_no')->get();
        foreach ($passports as $passport) {
            Gate::authorize('updateMedicalSlip', $passport);
        }

        $current = PassportAgentAssignment::query()->whereIn('passport_entry_id', $ids)->current()
            ->get()->keyBy('passport_entry_id');
        $problems = [];
        foreach ($passports as $passport) {
            $row = $current->get($passport->id);
            $problem = match (true) {
                $passport->medical_slip_date !== null => 'already has a medical slip',
                $passport->current_return_id !== null => 'is returned to its owner',
                $row === null => 'has no approved processing agent',
                $row->undo_requested_at !== null => 'has an undo of its agent waiting for the Operations Head',
                default => null,
            };
            if ($problem !== null) {
                $problems[] = "{$passport->passport_number} {$problem}";
            }
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['passport_ids' => implode(' · ', $problems)]);
        }
        if ($current->pluck('recruitment_agent_id')->unique()->count() > 1) {
            throw ValidationException::withMessages([
                'passport_ids' => 'Tick passports of one processing agent only: each save makes one final group of one agent.',
            ]);
        }

        $agentId = (int) $current->first()->recruitment_agent_id;
        $existing = null;
        if ($request->filled('final_group_id')) {
            // An existing final group of the same agent (user, 2026-12-31: later slips join it).
            $existing = AgentGroup::query()->whereKey((int) $request->input('final_group_id'))->where('is_final', true)->first();
            if ($existing === null || (int) $existing->recruitment_agent_id !== $agentId) {
                throw ValidationException::withMessages([
                    'final_group_id' => 'Pick a final group of this processing agent.',
                ]);
            }
        }

        $group = DB::transaction(function () use ($passports, $dates, $request, $medicals, $agentId, $existing) {
            $group = $existing ?? AgentGroup::start($agentId, min($dates), $request->user()->id, final: true);
            // A final group is dated with its first slip date.
            if ($existing !== null && min($dates) < $existing->assigned_date->toDateString()) {
                $existing->forceFill(['assigned_date' => min($dates)])->save();
            }
            foreach ($passports as $passport) {
                $medicals->updateSlip($passport, ['medical_slip_date' => $dates[$passport->id]], $request->user(), $group);
            }

            return $group;
        });

        return response()->json(['data' => [
            'group' => ['id' => $group->id, 'name' => $group->name],
            'count' => $passports->count(),
            'added_to_existing' => $existing !== null,
        ]]);
    }

    /**
     * GET /medical-slips/final-groups?passport_ids[]= — the final groups of the ticked
     * passports' processing agent, newest first, to add later slips to one (user, 2026-12-31).
     * None when they have no agent or more than one.
     */
    public function finalGroups(Request $request): JsonResponse
    {
        $ids = $request->validate([
            'passport_ids' => ['required', 'array', 'min:1', 'max:500'],
            'passport_ids.*' => ['integer'],
        ])['passport_ids'];
        $agents = PassportAgentAssignment::query()->whereIn('passport_entry_id', $ids)->current()
            ->distinct()->pluck('recruitment_agent_id');
        if ($agents->count() !== 1) {
            return response()->json(['data' => []]);
        }

        $groups = AgentGroup::query()->where('recruitment_agent_id', $agents->first())->where('is_final', true)
            ->withCount(['assignments as passports_count' => fn ($q) => $q->withAgent()])
            ->orderByDesc('id')->get();
        $slipDates = PassportAgentAssignment::query()->whereIn('agent_group_id', $groups->pluck('id'))
            ->join('passport_entries as p', 'p.id', '=', 'passport_agent_assignments.passport_entry_id')
            ->whereNotNull('p.medical_slip_date')
            ->groupBy('agent_group_id')
            ->selectRaw('agent_group_id, min(p.medical_slip_date) as first, max(p.medical_slip_date) as last')
            ->get()->keyBy('agent_group_id');

        return response()->json(['data' => $groups->map(fn (AgentGroup $g) => [
            'id' => $g->id,
            'name' => $g->name,
            'passports_count' => $g->passports_count,
            'slip_date_from' => $slipDates->get($g->id)?->first,
            'slip_date_to' => $slipDates->get($g->id)?->last,
        ])->values()]);
    }
}

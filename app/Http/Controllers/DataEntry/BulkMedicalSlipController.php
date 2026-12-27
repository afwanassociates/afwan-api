<?php

namespace App\Http\Controllers\DataEntry;

use App\Http\Controllers\Controller;
use App\Http\Requests\DataEntry\BulkMedicalSlipRequest;
use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Services\MedicalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Add medical slip" for the ticked passports on Ready for Medical (user, 2026-12-27; the
 * single button is gone): a slip date per passport (often the same), and they become one
 * final medical group of their processing agent (Bangladesh_One_Final_1, …), a new one on
 * every save, dated with its first slip date. All of them or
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

        $group = DB::transaction(function () use ($passports, $current, $dates, $request, $medicals) {
            $group = AgentGroup::start((int) $current->first()->recruitment_agent_id, min($dates), $request->user()->id, final: true);
            foreach ($passports as $passport) {
                $medicals->updateSlip($passport, ['medical_slip_date' => $dates[$passport->id]], $request->user(), $group);
            }

            return $group;
        });

        return response()->json(['data' => [
            'group' => ['id' => $group->id, 'name' => $group->name],
            'count' => $passports->count(),
        ]]);
    }
}

<?php

namespace App\Http\Controllers\Agents;

use App\Enums\AgentAssignmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgentAssignmentResource;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Services\AgentAssignmentService;
use App\Support\Like;
use App\Support\Normalize;
use App\Support\PassportSearch;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Undo an approved recruitment agent, in two hands: data entry asks (Ready for Medical
 * tab, with the reason), the operations head approves it (the passport goes back to
 * Waiting for Agent) or rejects it (the agent stays).
 */
class AgentUndoController extends Controller
{
    private const RELATIONS = ['agent', 'assigner', 'approver', 'undoRequester', 'passportEntry.reference', 'passportEntry.company'];

    public function __construct(private readonly AgentAssignmentService $service) {}

    /**
     * Data entry: ask to undo the approved agent of the ticked passports (one or many), with
     * one reason. The ones that cannot be asked are skipped with the reason.
     */
    public function bulk(Request $request): JsonResponse
    {
        // Data entry asks; the operations head decides (never asks).
        abort_unless(Permissions::allows($request->user(), 'agents.request_undo'), 403, 'You may not ask to undo agents.');

        $ids = $request->validate([
            'passport_ids' => ['required', 'array', 'min:1', 'max:500'],
            'passport_ids.*' => ['integer', 'distinct'],
        ])['passport_ids'];
        $reason = $this->reason($request, 'Enter why the agents should be undone.');

        $passports = PassportEntry::query()->whereIn('id', $ids)->get()->keyBy('id');
        $user = $request->user();
        $describe = fn (int $id) => [
            'id' => $id,
            'passport_number' => $passports->get($id)?->passport_number,
            'passport_name' => $passports->get($id)?->passport_name,
        ];

        $result = $this->service->bulk($passports->keys()->all(), function (int $id) use ($passports, $reason, $user, $describe) {
            $passport = $passports->get($id);
            if (! $user->can('requestUndo', [PassportAgentAssignment::class, $passport])) {
                throw ValidationException::withMessages(['passport' => 'You are not allowed to undo the agent of this passport.']);
            }
            $this->service->requestUndo($passport, $reason, $user);

            return $describe($id);
        }, $describe);

        return response()->json(['data' => $result]);
    }

    /**
     * The operations head: the undo requests waiting, oldest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewApprovals', PassportAgentAssignment::class);

        $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:300'],
        ]);
        $search = trim((string) $request->input('q'));

        $rows = PassportAgentAssignment::query()
            ->where('status', AgentAssignmentStatus::Approved->value)
            ->whereNull('replaced_by_id')
            ->whereNotNull('undo_requested_at')
            ->whereHas('passportEntry')
            // Digits only: the passport's SL, exactly; else its name or number, or the agent's name.
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereHas('passportEntry', fn (Builder $p) => PassportSearch::apply($p, $search))
                ->when(! PassportSearch::isSerial($search), fn (Builder $q) => $q
                    ->orWhereHas('agent', fn (Builder $a) => $a->where('name', 'like', Like::contains($search))))))
            ->with(self::RELATIONS)
            ->orderBy('undo_requested_at');

        return AgentAssignmentResource::collection($rows->paginate($request->integer('per_page', 50))->withQueryString());
    }

    /**
     * The operations head approves the ticked undo requests (one or many): each passport goes
     * back to Waiting for Agent. Ones they asked for, or that cannot be undone now, are skipped
     * with the reason.
     */
    public function bulkApprove(Request $request): JsonResponse
    {
        Gate::authorize('viewApprovals', PassportAgentAssignment::class);

        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
        ])['ids'];

        $rows = PassportAgentAssignment::query()->whereIn('id', $ids)->with('passportEntry')->get()->keyBy('id');
        $user = $request->user();
        $describe = fn (int $id) => [
            'id' => $id,
            'passport_number' => $rows->get($id)?->passportEntry?->passport_number,
            'passport_name' => $rows->get($id)?->passportEntry?->passport_name,
        ];

        $result = $this->service->bulk($rows->keys()->all(), function (int $id) use ($rows, $user, $describe) {
            $row = $rows->get($id);
            if (! $user->can('decideUndo', $row)) {
                throw ValidationException::withMessages(['assignment' => 'You cannot approve an undo you asked for yourself.']);
            }
            $this->service->approveUndo($row, $user);

            return $describe($id);
        }, $describe);

        return response()->json(['data' => $result]);
    }

    public function reject(Request $request, PassportAgentAssignment $assignment): AgentAssignmentResource
    {
        Gate::authorize('decideUndo', $assignment);

        $reason = $this->reason($request, 'Enter why the undo is rejected.');

        return new AgentAssignmentResource($this->service->rejectUndo($assignment, $request->user(), $reason)->load(self::RELATIONS));
    }

    /**
     * @throws ValidationException
     */
    private function reason(Request $request, string $missing): string
    {
        $reason = Normalize::name($request->string('reason')->toString());
        if ($reason === null || $reason === '') {
            throw ValidationException::withMessages(['reason' => $missing]);
        }
        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'The reason may not be longer than 500 characters.']);
        }

        return $reason;
    }
}

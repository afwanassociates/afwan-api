<?php

namespace App\Http\Controllers\DataEntry;

use App\Exceptions\WorkflowException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DataEntry\BulkReturnPassportsRequest;
use App\Http\Requests\DataEntry\ReturnPassportRequest;
use App\Http\Resources\PassportEntryResource;
use App\Models\PassportEntry;
use App\Services\PassportReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PassportReturnController extends Controller
{
    /**
     * Return the passport to its owner, at any step (the operations head). It
     * leaves every working list and takes no step until the return is undone.
     */
    public function store(ReturnPassportRequest $request, PassportEntry $passport, PassportReturnService $returns): PassportEntryResource
    {
        Gate::authorize('returnPassport', $passport);

        $returns->returnPassport($passport, $request->validated(), $request->user());

        return new PassportEntryResource($passport->load(PassportEntryResource::RELATIONS));
    }

    /**
     * Undo the return: back to exactly the step it was at; the return stays
     * in the history as undone.
     */
    public function destroy(Request $request, PassportEntry $passport, PassportReturnService $returns): PassportEntryResource
    {
        Gate::authorize('undoReturn', $passport);

        $returns->undo($passport, $request->user());

        return new PassportEntryResource($passport->load(PassportEntryResource::RELATIONS));
    }

    /**
     * Return many passports to their owners at once (one receiver and date). Each is checked
     * as a single return is; the ones that cannot be returned are skipped with the reason.
     */
    public function bulkStore(BulkReturnPassportsRequest $request, PassportReturnService $returns): JsonResponse
    {
        $data = $request->safe()->except('passport_ids');
        $user = $request->user();

        return $this->each($request->validated('passport_ids'), function (PassportEntry $passport) use ($returns, $data, $user) {
            if ($user->cannot('returnPassport', $passport)) {
                return $passport->isReturned()
                    ? 'This passport is already returned.'
                    : 'A passport cannot be returned once its flight is confirmed.';
            }
            $returns->returnPassport($passport, $data, $user);

            return null;
        });
    }

    /**
     * Undo the return of many passports at once: each back to the step it was at; those
     * not returned (any more) are skipped with the reason.
     */
    public function bulkDestroy(Request $request, PassportReturnService $returns): JsonResponse
    {
        $ids = $request->validate([
            'passport_ids' => ['required', 'array', 'min:1', 'max:'.BulkReturnPassportsRequest::MAX],
            'passport_ids.*' => ['integer', 'distinct'],
        ], ['passport_ids.required' => 'Tick at least one passport.'])['passport_ids'];
        $user = $request->user();

        return $this->each($ids, function (PassportEntry $passport) use ($returns, $user) {
            if ($user->cannot('undoReturn', $passport)) {
                return 'This passport is not returned, so there is nothing to undo.';
            }
            $returns->undo($passport, $user);

            return null;
        });
    }

    /**
     * Run $apply on each passport (null: done; a string: skipped, with that reason).
     *
     * @param  list<int>  $ids
     * @param  callable(PassportEntry): ?string  $apply
     */
    private function each(array $ids, callable $apply): JsonResponse
    {
        // Only the operations head (and admins) return passports: refuse the whole request.
        Gate::authorize('returnAny', PassportEntry::class);

        $passports = PassportEntry::query()->whereIn('id', $ids)->get()->keyBy('id');
        $updated = [];
        $skipped = [];

        foreach (array_values(array_unique($ids)) as $id) {
            $passport = $passports->get($id);
            $row = ['id' => $id, 'passport_number' => $passport?->passport_number, 'passport_name' => $passport?->passport_name];
            try {
                $reason = $passport === null ? 'This passport was not found.' : $apply($passport);
            } catch (WorkflowException $e) {
                $reason = $e->getMessage();
            }
            if ($reason === null) {
                $updated[] = $row;
            } else {
                $skipped[] = [...$row, 'reason' => $reason];
            }
        }

        return response()->json(['data' => ['updated' => $updated, 'skipped' => $skipped]]);
    }
}

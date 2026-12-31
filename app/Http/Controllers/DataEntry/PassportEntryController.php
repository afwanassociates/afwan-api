<?php

namespace App\Http\Controllers\DataEntry;

use App\Enums\MedicalStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\DataEntry\ListPassportEntriesRequest;
use App\Http\Requests\DataEntry\StorePassportEntryRequest;
use App\Http\Requests\DataEntry\UpdatePassportEntryRequest;
use App\Http\Resources\PassportEntryResource;
use App\Http\Resources\PassportListResource;
use App\Http\Resources\PassportOverviewResource;
use App\Models\PassportActivity;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Services\AgentAssignmentService;
use App\Services\PassportScanService;
use App\Services\WorkflowService;
use App\Support\AgentTabs;
use App\Support\Like;
use App\Support\LocalDate;
use App\Support\MedicalListCsv;
use App\Support\PassportOverviewCsv;
use App\Support\PassportSearch;
use App\Support\Permissions;
use App\Support\Workflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PassportEntryController extends Controller
{
    /**
     * Paginated, searchable list of passport entries. view=overview returns the
     * lean All Passports overview instead of the full entries; mode=passport_entered
     * keeps only passports whose medical has not started (the Passport List page);
     * mode=medical shows one Medical page tab (medical_status), Pending by slip
     * date oldest first and the other tabs newest first, ignoring sort.
     */
    public function index(ListPassportEntriesRequest $request, PassportOverviewCsv $csv, MedicalListCsv $medicalCsv): AnonymousResourceCollection|StreamedResponse
    {
        // The read-only overview is open to accounts too; every other list is not.
        Gate::authorize($request->isOverview() ? 'viewOverview' : 'viewAny', PassportEntry::class);
        // The passport team's pages (Settings → Permissions): Medical, and the Passport Entry List
        // (stage=passport, or the older mode=passport_entered).
        if ($request->isMedicalMode()) {
            Permissions::authorizeTeamPage($request->user(), 'flow.medical');
        } elseif (! $request->isOverview() && ($request->validated('stage') === 'passport' || $request->isPassportEntered())) {
            Permissions::authorizeTeamPage($request->user(), 'flow.entry_list');
        }

        $search = trim((string) $request->validated('q'));
        $reference = trim((string) $request->validated('reference'));
        $company = trim((string) $request->validated('company'));
        // The overview ignores sort and direction (they are not validated there).
        $sort = $request->validated('sort', 'created_at');
        $direction = $request->validated('direction', 'desc');
        // mode=passport_entered lists only passports whose medical has not
        // started (no slip date, no result; so never unfit).
        $mode = $request->validated('mode');
        $medicalStatus = match ($mode) {
            ListPassportEntriesRequest::PASSPORT_ENTERED => MedicalStatus::NotStarted->value,
            // The Medical page shows one tab at a time, pending by default.
            ListPassportEntriesRequest::MEDICAL => $request->validated('medical_status', MedicalStatus::Pending->value),
            default => $request->validated('medical_status'),
        };
        $overview = $request->isOverview();

        // Columns are qualified: the current medical record is joined in.
        $sortColumn = match ($sort) {
            'medical_date', 'valid_until' => PassportEntry::CURRENT_MEDICAL.".{$sort}",
            'status_date' => 'passport_entries.stage_status_date',
            default => "passport_entries.{$sort}",
        };

        // The Medical page's Pending tab: longest waiting since the slip first.
        if ($mode === ListPassportEntriesRequest::MEDICAL && $medicalStatus === MedicalStatus::Pending->value) {
            [$sortColumn, $direction] = ['passport_entries.medical_slip_date', 'asc'];
        }

        $entries = PassportEntry::query()
            ->with($overview ? PassportOverviewResource::RELATIONS : PassportEntryResource::RELATIONS)
            // Returned passports leave every working list: they have their own page. All Passports
            // shows every passport (returned ones too) under "All steps"; its "Returned" step
            // (returned=1) lists only them, and any other step leaves them out.
            ->when(
                $overview && $request->boolean('returned'),
                fn (Builder $query) => $query->whereNotNull('passport_entries.current_return_id'),
                fn (Builder $query) => $query->when(
                    ! $overview || $request->has('stage') || $request->has('stage_status'),
                    fn (Builder $query) => $query->notReturned(),
                ),
            )
            ->withCurrentMedical()
            // Unfit passports have their own list (medical_status=unfit) and are
            // left out by default; medical_status=all applies no medical filter.
            ->when(
                $medicalStatus === null,
                fn (Builder $query) => $query->withoutUnfit(),
                fn (Builder $query) => $query->when(
                    $medicalStatus !== ListPassportEntriesRequest::ALL_MEDICAL_STATUSES,
                    fn (Builder $query) => $query->whereMedicalStatus(MedicalStatus::from($medicalStatus)),
                ),
            )
            // Digits only: the SL, exactly; else the name, passport number, reference or company.
            ->when($search !== '', fn (Builder $query) => PassportSearch::apply($query, $search, fn (Builder $query) => $query
                ->orWhereHas('reference', fn (Builder $query) => $query->where('name', 'like', Like::contains($search)))
                ->orWhereHas('company', fn (Builder $query) => $query->where('name', 'like', Like::contains($search)))))
            ->when($reference !== '', fn (Builder $query) => $query->whereHas('reference', fn (Builder $query) => $query->where('name', 'like', Like::contains($reference))))
            ->when($company !== '', fn (Builder $query) => $query->whereHas('company', fn (Builder $query) => $query->where('name', 'like', Like::contains($company))))
            ->when($request->has('stage'), fn (Builder $query) => $query->where('passport_entries.current_stage', $request->validated('stage')))
            ->when($request->has('stage_status'), fn (Builder $query) => $query->where('passport_entries.stage_status', $request->validated('stage_status')))
            ->when($request->has('reference_id'), fn (Builder $query) => $query->where('reference_id', $request->integer('reference_id')))
            ->when($request->has('reference_type'), fn (Builder $query) => $query->whereHas('reference', fn (Builder $query) => $query->where('kind', $request->validated('reference_type'))))
            ->when($request->has('agent_status'), fn (Builder $query) => match ($request->validated('agent_status')) {
                'pending' => $query->whereHas('pendingAgentAssignment'),
                'approved' => $query->whereHas('currentAgentAssignment'),
                'none' => $query->whereDoesntHave('currentAgentAssignment')->whereDoesntHave('pendingAgentAssignment'),
            })
            ->when($request->has('company_id'), fn (Builder $query) => $query->where('company_id', $request->integer('company_id')))
            ->when($request->has('company_country_code'), fn (Builder $query) => $query->whereHas('company', fn (Builder $query) => $query->where('country_code', $request->validated('company_country_code'))))
            ->when($request->has('received_from'), fn (Builder $query) => $query->whereDate('passport_received_date', '>=', $request->validated('received_from')))
            ->when($request->has('received_to'), fn (Builder $query) => $query->whereDate('passport_received_date', '<=', $request->validated('received_to')))
            // The current step's status date (All Passports' date filter).
            ->when($request->has('status_date_from'), fn (Builder $query) => $query->where('passport_entries.stage_status_date', '>=', $request->validated('status_date_from')))
            ->when($request->has('status_date_to'), fn (Builder $query) => $query->where('passport_entries.stage_status_date', '<=', $request->validated('status_date_to')));

        // The Medical page's Fit and Expiring soon tabs hold only passports not
        // yet marked Online; once marked they move to Calling pending.
        if ($mode === ListPassportEntriesRequest::MEDICAL && in_array($medicalStatus, ListPassportEntriesRequest::UNMARKED_TABS, true)) {
            $entries->whereNull('passport_entries.entry_mode');
        }

        // The agent-wise tabs (with_agent_counts=1, the Medical page): the same list per
        // current recruitment agent, before the agent filter.
        $agentCounts = $request->boolean('with_agent_counts') ? AgentTabs::count(clone $entries) : null;

        // Recruitment agent: an agent id (its current passports) or "none" (no approved agent).
        $entries->when($request->has('recruitment_agent_id'), fn (Builder $query) => $query->whereRecruitmentAgent($request->validated('recruitment_agent_id')));

        $entries = $entries
            ->orderBy($sortColumn, $direction)
            ->orderBy('passport_entries.id', $direction);

        // All Passports: export=csv downloads every row with the same searches.
        if ($overview && $request->validated('export') === 'csv') {
            Permissions::authorizeExport($request->user());

            return $csv->download($entries);
        }

        // The Medical page: export=csv downloads the tab with the same searches and agent.
        if ($mode === ListPassportEntriesRequest::MEDICAL && $request->validated('export') === 'csv') {
            Permissions::authorizeExport($request->user());

            return $medicalCsv->download($entries, (string) $medicalStatus);
        }

        $entries = $entries
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        $rows = $overview
            ? PassportOverviewResource::collection($entries)
            : PassportListResource::collection($entries);

        return $agentCounts === null ? $rows : $rows->additional(['agent_counts' => $agentCounts]);
    }

    /**
     * Record a received passport.
     */
    public function store(StorePassportEntryRequest $request, WorkflowService $workflow, PassportScanService $scans, AgentAssignmentService $agents): PassportEntryResource
    {
        Gate::authorize('create', PassportEntry::class);

        $agentId = $request->validated('recruitment_agent_id');

        // The entry, its scan copy and the chosen recruitment agent (waiting for the
        // operations head) are saved together.
        $entry = DB::transaction(function () use ($request, $workflow, $scans, $agents, $agentId) {
            $entry = new PassportEntry($request->safe()->except(['scan', 'recruitment_agent_id']));
            $entry->created_by = $request->user()->id;
            $entry->updated_by = $request->user()->id;
            $entry->save();
            $workflow->recompute($entry);

            if ($agentId !== null) {
                if (! $request->user()->can('assign', [PassportAgentAssignment::class, $entry])) {
                    throw ValidationException::withMessages(['recruitment_agent_id' => 'You may not assign the recruitment agent.']);
                }
                $agents->assign($entry, [
                    'recruitment_agent_id' => (int) $agentId,
                    'assigned_date' => LocalDate::today()->toDateString(),
                ], $request->user(), firstOnly: true);
            }

            return $scans->store($entry, $request->file('scan'));
        });

        return new PassportEntryResource($entry->load(PassportEntryResource::RELATIONS));
    }

    /**
     * A single passport entry.
     */
    public function show(PassportEntry $passport): PassportEntryResource
    {
        Gate::authorize('view', $passport);

        return new PassportEntryResource($passport->load(PassportEntryResource::RELATIONS));
    }

    /**
     * Edit a passport entry.
     */
    public function update(UpdatePassportEntryRequest $request, PassportEntry $passport, WorkflowService $workflow, PassportScanService $scans): PassportEntryResource
    {
        Gate::authorize('update', $passport);

        DB::transaction(function () use ($request, $passport, $workflow, $scans) {
            $passport->fill($request->safe()->except(['scan', 'recruitment_agent_id']));
            $passport->updated_by = $request->user()->id;
            $passport->save();

            $changed = array_keys(array_diff_key($passport->getChanges(), array_flip(['updated_at', 'updated_by'])));
            if ($changed !== []) {
                PassportActivity::record($passport, Workflow::PASSPORT, 'edit', 'Passport details edited', [
                    ['label' => 'Changed', 'value' => implode(', ', array_map(fn (string $key) => str($key)->replace('_id', '')->replace('_', ' ')->ucfirst()->toString(), $changed))],
                ], $request->user());
            }

            // A pending passport's status date is its received date.
            if ($passport->wasChanged('passport_received_date')) {
                $workflow->recompute($passport);
            }

            // Required while the passport has no scan yet; otherwise an optional replacement.
            if ($request->hasFile('scan')) {
                $scans->store($passport, $request->file('scan'));
            }
        });

        return new PassportEntryResource($passport->load(PassportEntryResource::RELATIONS));
    }

    /**
     * Passports are never deleted (PassportEntryPolicy::delete refuses everyone);
     * kept so the route answers 403 instead of 405.
     */
    public function destroy(Request $request, PassportEntry $passport): Response
    {
        Gate::authorize('delete', $passport);

        $passport->deleted_by = $request->user()->id;
        $passport->save();
        $passport->delete();

        return response()->noContent();
    }
}

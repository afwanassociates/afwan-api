<?php

namespace App\Support;

use App\Http\Resources\CompanyPassportResource;
use App\Http\Resources\PassportEntryResource;
use App\Http\Resources\PassportOverviewResource;
use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The passports behind a company or reference report number, grouped like the returned list:
 * by company (a reference's passports) or by reference (a company's). Groups A–Z, those
 * without one last, newest first in a group; group_counts gives each group's count over every
 * page for its heading. Filters: place (a report column), company_id, reference_id, stage,
 * stage_status; export=csv downloads them all.
 */
class GroupedPassports
{
    public function __construct(protected PassportPlaces $places, protected PassportOverviewCsv $csv) {}

    /**
     * @param  Builder<PassportEntry>  $passports
     * @param  'company_id'|'reference_id'  $groupBy
     */
    public function respond(Request $request, Builder $passports, string $groupBy, string $fileName): AnonymousResourceCollection|StreamedResponse
    {
        $export = $request->input('export') === 'csv';
        if ($export) {
            Permissions::authorizeExport($request->user());
        }

        $passports->when($request->filled('company_id'), fn (Builder $query) => $query->where('passport_entries.company_id', $request->integer('company_id')))
            ->when($request->filled('reference_id'), fn (Builder $query) => $query->where('passport_entries.reference_id', $request->integer('reference_id')))
            ->when($request->has('stage'), fn (Builder $query) => $query->where('passport_entries.current_stage', $request->input('stage')))
            ->when($request->has('stage_status'), fn (Builder $query) => $query->where('passport_entries.stage_status', $request->input('stage_status')));
        $this->places->where($passports, $request->input('place'));

        $groupName = $groupBy === 'company_id'
            ? Company::withTrashed()->select('name')->whereColumn('companies.id', 'passport_entries.company_id')
            : Party::query()->select('name')->whereColumn('parties.id', 'passport_entries.reference_id');
        $ordered = (clone $passports)
            ->with($export ? PassportOverviewResource::RELATIONS : PassportEntryResource::RELATIONS)
            ->orderByRaw("passport_entries.{$groupBy} is null")
            ->orderBy($groupName)
            ->orderBy("passport_entries.{$groupBy}")
            ->orderByDesc('passport_entries.created_at')
            ->orderByDesc('passport_entries.id');

        if ($export) {
            return $this->csv->download($ordered, $fileName);
        }

        $counts = (clone $passports)->toBase()
            ->selectRaw("passport_entries.{$groupBy} as group_id, count(*) as n")
            ->groupBy("passport_entries.{$groupBy}")
            ->get()
            ->map(fn (object $row) => ['id' => $row->group_id === null ? null : (int) $row->group_id, 'count' => (int) $row->n])
            ->values();

        return CompanyPassportResource::collection($ordered->paginate($request->integer('per_page', 15))->withQueryString())
            ->additional(['group_by' => $groupBy === 'company_id' ? 'company' : 'reference', 'group_counts' => $counts]);
    }
}

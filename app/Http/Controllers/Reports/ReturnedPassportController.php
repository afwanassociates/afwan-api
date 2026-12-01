<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReturnedPassportsRequest;
use App\Http\Resources\ReturnedPassportResource;
use App\Models\PassportEntry;
use App\Models\PassportReturn;
use App\Support\Like;
use App\Support\LocalDate;
use App\Support\Normalize;
use App\Support\Permissions;
use App\Support\Workflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReturnedPassportController extends Controller
{
    /**
     * The returns in force (undone ones are only in the passport history), reference-wise:
     * by reference name (passports without one last), newest return first within each.
     * meta.reference_counts: how many returns each reference has with these filters (every
     * page). export=csv downloads every row with the same filters and order.
     */
    public function __invoke(ReturnedPassportsRequest $request, Workflow $workflow): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('viewReturned', PassportEntry::class);

        $search = trim((string) $request->validated('q'));

        $query = PassportReturn::query()
            ->with(ReturnedPassportResource::RELATIONS)
            ->whereNull('undone_at')
            ->whereHas('passportEntry', fn (Builder $query) => $query
                ->whereColumn('passport_entries.current_return_id', 'passport_returns.id')
                ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->where('passport_name', 'like', Like::contains($search))
                    ->orWhere('passport_number', 'like', Like::contains((string) Normalize::passportNumber($search)))))
                ->when($request->validated('company_id'), fn (Builder $query, int|string $id) => $query->where('company_id', (int) $id))
                ->when($request->validated('reference_id'), fn (Builder $query, int|string $id) => $query->where('reference_id', (int) $id)))
            ->when($request->validated('date_from'), fn (Builder $query, string $date) => $query->where('return_date', '>=', $date))
            ->when($request->validated('date_to'), fn (Builder $query, string $date) => $query->where('return_date', '<=', $date));

        // Reference-wise: the reference's name, no reference last.
        $referenceName = '(select parties.name from passport_entries left join parties on parties.id = passport_entries.reference_id where passport_entries.id = passport_returns.passport_entry_id)';
        $ordered = (clone $query)
            ->orderByRaw("{$referenceName} is null")
            ->orderByRaw($referenceName)
            ->orderByDesc('return_date')
            ->orderByDesc('id');

        if ($request->validated('export') === 'csv') {
            Permissions::authorizeExport($request->user());

            return $this->csv($ordered, $workflow);
        }

        $counts = PassportReturn::query()
            ->whereIn('passport_returns.id', (clone $query)->select('passport_returns.id'))
            ->join('passport_entries', 'passport_entries.id', '=', 'passport_returns.passport_entry_id')
            ->groupBy('passport_entries.reference_id')
            ->selectRaw('passport_entries.reference_id as reference_id, count(*) as returns')
            ->get()
            ->map(fn ($row) => [
                'reference_id' => $row->reference_id === null ? null : (int) $row->reference_id,
                'count' => (int) $row->returns,
            ])->values();

        return ReturnedPassportResource::collection(
            $ordered->paginate($request->integer('per_page', 15))->withQueryString(),
        )->additional(['meta' => ['reference_counts' => $counts]]);
    }

    /**
     * @param  Builder<PassportReturn>  $query
     */
    protected function csv(Builder $query, Workflow $workflow): StreamedResponse
    {
        $filename = 'returned-passports-'.LocalDate::today()->format('d-m-Y').'.csv';
        $cell = fn (mixed $value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;

        return response()->streamDownload(function () use ($query, $workflow, $cell) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'No.', 'Passport name', 'Passport number', 'Reference', 'Company', 'Was at', 'Return date',
                'Receiver name', 'Receiver phone', 'Receiver NID / Passport no.', 'Remarks', 'Returned by',
            ], escape: '');

            foreach ($query->lazy() as $return) {
                $passport = $return->passportEntry;

                fputcsv($out, array_map($cell, [
                    $passport->entry_no,
                    $passport->passport_name,
                    $passport->passport_number,
                    $passport->reference?->name,
                    $passport->company?->name,
                    ReturnedPassportResource::stageLabel($workflow, $return->stage),
                    $return->return_date->format('d-m-Y'),
                    $return->receiver_name,
                    $return->receiver_phone,
                    $return->receiver_id_no,
                    $return->remarks,
                    $return->returner?->name,
                ]), escape: '');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

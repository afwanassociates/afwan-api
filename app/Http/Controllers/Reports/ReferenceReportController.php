<?php

namespace App\Http\Controllers\Reports;

use App\Enums\PartyType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReferenceReportRequest;
use App\Http\Requests\Reports\ReportPassportsRequest;
use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Support\GroupedPassports;
use App\Support\LocalDate;
use App\Support\Permissions;
use App\Support\ReferenceReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The reference-wise report, read only for every staff role: like the
 * company report (CompanyReportController), without quota or balance.
 */
class ReferenceReportController extends Controller
{
    public function __construct(protected ReferenceReport $report) {}

    /**
     * One row per reference with its passport counts (paginated, with totals),
     * or the whole report as a CSV download with export=csv.
     */
    public function index(ReferenceReportRequest $request): JsonResponse|StreamedResponse
    {
        Gate::authorize('viewReport', Party::class);

        $query = $this->report->query($request->validated());

        if ($request->validated('export') === 'csv') {
            Permissions::authorizeExport($request->user());

            return $this->csv($query);
        }

        $page = $query->paginate($request->integer('per_page', 50))->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (Party $reference) => $this->report->row($reference))->all(),
            'totals' => $this->report->totals($this->report->query($request->validated())),
            // The chosen reference / company, so the filters can show their names after a reload.
            'filters' => [
                'reference' => $this->filterReference($request->validated('reference_id')),
                'company' => $this->filterCompany($request->validated('company_id')),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * A reference's passports, every medical status included (paginated), company-wise:
     * `place` keeps one count column's (Medical pending, In process, …), `company_id` one
     * company's. export=csv downloads every one of them.
     */
    public function passports(ReportPassportsRequest $request, Party $reference, GroupedPassports $list): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('viewReport', Party::class);
        abort_unless($reference->type === PartyType::Client, 404);

        return $list->respond($request, $reference->passportEntries()->getQuery(), 'company_id', 'reference-'.(Str::slug($reference->name) ?: $reference->id).'-passports');
    }

    /**
     * The passports behind a totals-row number: every reference's (the report's type,
     * reference and company filters), optionally of one count column; company-wise.
     */
    public function allPassports(ReportPassportsRequest $request, GroupedPassports $list): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('viewReport', Party::class);

        $passports = PassportEntry::query()
            ->whereHas('reference', fn (Builder $query) => $query->where('type', PartyType::Client->value)
                ->when($request->validated('type'), fn (Builder $query, string $type) => $query->where('kind', $type)));

        return $list->respond($request, $passports, 'company_id', 'reference-report-passports');
    }

    /**
     * Stream the report as UTF-8 CSV (with a BOM so Excel reads it right), a
     * totals row last, and the date in the file name as DD-MM-YYYY.
     *
     * @param  Builder<Party>  $query
     */
    protected function csv(Builder $query): StreamedResponse
    {
        $countColumns = $this->report->countColumns();
        $totals = $this->report->totals(clone $query);
        $filename = 'reference-report-'.LocalDate::today()->format('d-m-Y').'.csv';

        return response()->streamDownload(function () use ($query, $countColumns, $totals) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'ID', 'Reference', 'Phone',
                ...$this->report->columnLabels(),
            ], escape: '');

            foreach ($query->lazy() as $reference) {
                $row = $this->report->row($reference);

                fputcsv($out, [
                    $row['id'],
                    $this->cell($row['name']),
                    $this->cell($row['phone']),
                    ...array_map(fn (string $column) => $row[$column], $countColumns),
                ], escape: '');
            }

            fputcsv($out, [
                'Total', '', '',
                ...array_map(fn (string $column) => $totals[$column], $countColumns),
            ], escape: '');

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array{id: int, name: string, type: string, type_label: string}|null
     */
    protected function filterReference(int|string|null $id): ?array
    {
        $reference = $id === null ? null : Party::query()->clients()->find($id);

        return $reference === null ? null : [
            'id' => $reference->id,
            'name' => $reference->name,
            'type' => $reference->kind?->value,
            'type_label' => $reference->kind?->label(),
        ];
    }

    /**
     * @return array{id: int, name: string, country_code: string}|null
     */
    protected function filterCompany(int|string|null $id): ?array
    {
        $company = $id === null ? null : Company::withTrashed()->find($id);

        return $company === null ? null : ['id' => $company->id, 'name' => $company->name, 'country_code' => $company->country_code];
    }

    /**
     * Stop spreadsheet apps from running a text cell as a formula.
     */
    protected function cell(?string $value): ?string
    {
        return $value !== null && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;
    }
}

<?php

namespace App\Support;

use App\Http\Resources\PassportEntryResource;
use App\Models\PassportEntry;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A Medical page tab as a CSV download: the rows of the list (same tab, searches, agent and
 * order), UTF-8 with a BOM so Excel reads it right, dates as DD-MM-YYYY and the date in the
 * file name.
 */
class MedicalListCsv
{
    public function __construct(protected Workflow $workflow) {}

    /**
     * @param  Builder<PassportEntry>  $query
     */
    public function download(Builder $query, string $tab): StreamedResponse
    {
        $filename = "medical-{$tab}-".LocalDate::today()->format('d-m-Y').'.csv';
        $query->with(PassportEntryResource::RELATIONS);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'No.', 'Passport name', 'Passport number', 'Company', 'Reference', 'Recruitment agent',
                'Medical slip date', 'Medical center', 'Medical date', 'Result', 'Valid until', 'Status',
            ], escape: '');

            foreach ($query->lazy() as $passport) {
                /** @var PassportEntry $passport */
                $medical = $passport->currentMedical;
                $agent = ($passport->currentAgentAssignment ?? $passport->pendingAgentAssignment)?->agent;

                fputcsv($out, array_map($this->cell(...), [
                    $passport->entry_no,
                    $passport->passport_name,
                    $passport->passport_number,
                    $passport->company?->name,
                    $passport->reference?->name,
                    $agent?->name,
                    $passport->medical_slip_date?->toDateString(),
                    $passport->medicalCenter?->name,
                    $medical?->medical_date?->toDateString(),
                    $medical?->result?->label(),
                    $medical?->valid_until?->toDateString(),
                    $this->workflow->latestStatus($passport)['text'] ?? null,
                ]), escape: '');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Dates as DD-MM-YYYY; text cells cannot start a spreadsheet formula.
     */
    protected function cell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return LocalDate::parse($value)->format('d-m-Y');
        }

        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;
    }
}

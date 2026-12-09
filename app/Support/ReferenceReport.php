<?php

namespace App\Support;

use App\Enums\PartyType;
use App\Models\Party;
use Illuminate\Database\Eloquent\Builder;

/**
 * The reference-wise report: one row per reference with the company report's
 * passport counts (App\Support\CompanyReport), without quota or balance.
 * Worked out at request time; nothing is stored.
 */
class ReferenceReport
{
    public function __construct(protected CompanyReport $companies, protected Workflow $workflow) {}

    /**
     * Count columns, in report order. Unlike the company report, each passport is counted
     * once, where it is now, so total = not_started + medical_pending + medical_unfit +
     * medical_fit + every <step>_done + returned:
     *
     * - not_started (Left over): not sent to medical yet;
     * - medical_pending: at medical, no result yet; medical_unfit: unfit;
     * - medical_fit: fit, the first step after medical (Calling) not done yet;
     * - <step>_done: that step is done and the next one is not (the last: flown);
     * - returned: handed back to the owner (only here, wherever it was);
     * - in_process (a sum, not a place): Medical pending to flight done, the Left over, the
     *   unfit and the returned left out.
     *
     * @return list<string>
     */
    public function countColumns(): array
    {
        return [
            'total', 'not_started', 'medical_pending', 'medical_fit',
            ...array_map(fn (string $key) => "{$key}_done", $this->workflow->recordStepKeys()),
            'in_process', 'returned', 'medical_unfit',
        ];
    }

    /**
     * The column names for the CSV, in countColumns() order.
     *
     * @return list<string>
     */
    public function columnLabels(): array
    {
        $steps = $this->workflow->recordStepLabels();

        return [
            'Total', 'Left over (not sent to medical)', 'Medical pending', 'Medical fit (next step not done)',
            ...array_map(fn (string $label) => "{$label} done", array_values($steps)),
            'In process', 'Returned', 'Unfit',
        ];
    }

    /**
     * The SQL aggregates behind countColumns().
     *
     * @return list<string>
     */
    protected function countSums(): array
    {
        $steps = $this->workflow->recordStepKeys();
        $live = 'current_return_id is null';
        $stage = fn (string $value) => "current_stage = '{$value}'";
        $firstAfterMedical = $steps[0] ?? Workflow::COMPLETED;

        $sums = [
            'count(*) as total',
            "sum({$live} and ".$stage(Workflow::PASSPORT).') as not_started',
            "sum({$live} and ".$stage('medical')." and coalesce(stage_status, '') not in ('fit', 'unfit')) as medical_pending",
            "sum({$live} and ".$stage('medical')." and stage_status = 'unfit') as medical_unfit",
            "sum({$live} and ((".$stage('medical')." and stage_status = 'fit') or ".$stage($firstAfterMedical).')) as medical_fit',
        ];
        foreach ($steps as $index => $key) {
            $sums[] = "sum({$live} and ".$stage($steps[$index + 1] ?? Workflow::COMPLETED).") as {$key}_done";
        }
        $sums[] = 'sum(current_return_id is not null) as returned';
        // Medical pending to flight done: sent to medical, not unfit, not returned.
        $sums[] = "sum({$live} and current_stage <> '".Workflow::PASSPORT."' and not (".$stage('medical')." and stage_status = 'unfit')) as in_process";

        return $sums;
    }

    /**
     * Columns the report may be sorted by.
     *
     * @return list<string>
     */
    public function sortable(): array
    {
        return ['name', 'type', ...$this->countColumns()];
    }

    /**
     * References that have passports (deleted ones left out), with their
     * counts, filtered and sorted. `reference_id` keeps one reference;
     * `company_id` counts only that company's passports and keeps only
     * references that have some.
     *
     * @param  array{search?: string|null, type?: string|null, reference_id?: int|string|null, company_id?: int|string|null, sort?: string|null}  $filters
     * @return Builder<Party>
     */
    public function query(array $filters = []): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : null;
        $sort = (string) ($filters['sort'] ?? 'name');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $sort = ltrim($sort, '-');

        $counts = array_map(fn (string $column) => "coalesce(stats.{$column}, 0) as {$column}", $this->countColumns());
        $stats = $this->companies->passportCounts('reference_id', companyId: $companyId, sums: $this->countSums());

        // References are client parties (agencies and persons).
        return Party::query()
            // Inner join: references without (that company's) passports drop out.
            ->joinSub($stats, 'stats', 'stats.reference_id', '=', 'parties.id')
            ->where('parties.type', PartyType::Client->value)
            ->select(['parties.id', 'parties.code', 'parties.name', 'parties.kind', 'parties.mobile', 'parties.rl_number', 'parties.is_active'])
            ->selectRaw(implode(', ', $counts))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('parties.name', 'like', Like::contains($search))
                ->orWhere('parties.mobile', 'like', Like::contains($search))
                ->orWhere('parties.code', 'like', Like::contains($search))
                ->orWhere('parties.rl_number', 'like', Like::contains($search))))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('parties.kind', $type))
            ->when($filters['reference_id'] ?? null, fn (Builder $query, int|string $id) => $query->where('parties.id', (int) $id))
            ->orderBy(match ($sort) {
                'name' => 'parties.name',
                'type' => 'parties.kind',
                default => $sort,
            }, $direction)
            ->orderBy('parties.name')
            ->orderBy('parties.id');
    }

    /**
     * Sums of every count column over the filtered references, for the totals row.
     *
     * @param  Builder<Party>  $query
     * @return array<string, int>
     */
    public function totals(Builder $query): array
    {
        $columns = $this->countColumns();

        $row = $query->toBase()
            ->newQuery()
            ->fromSub($query->toBase()->reorder(), 'report')
            ->selectRaw(implode(', ', array_map(fn (string $column) => "sum({$column}) as {$column}", $columns)))
            ->first();

        return collect($columns)
            ->mapWithKeys(fn (string $column) => [$column => (int) ($row->{$column} ?? 0)])
            ->all();
    }

    /**
     * One report row as an array (counts as integers).
     *
     * @return array<string, mixed>
     */
    public function row(Party $reference): array
    {
        return [
            'id' => $reference->id,
            'code' => $reference->code,
            'name' => $reference->name,
            'type' => $reference->kind?->value,
            'type_label' => $reference->kind?->label(),
            'phone' => $reference->mobile,
            'rl_number' => $reference->rl_number,
            'is_active' => (bool) $reference->is_active,
            ...collect($this->countColumns())->mapWithKeys(fn (string $column) => [$column => (int) $reference->getAttribute($column)])->all(),
        ];
    }
}

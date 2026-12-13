<?php

namespace App\Support;

use App\Enums\AgentAssignmentStatus;
use App\Models\PassportEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * The count columns of the company and reference reports. Each passport is counted once,
 * where it is now, so total = not_started + ready_for_medical + medical_pending + medical_fit
 * + every <step>_done + returned + medical_unfit:
 *
 * - not_started (Left over): not sent to medical yet and no approved recruitment agent
 *   (the Passport List's Waiting for Agent tab);
 * - ready_for_medical: not sent to medical yet, agent approved (the Ready for Medical tab);
 * - medical_pending: at medical, no result yet; medical_unfit: unfit;
 * - medical_fit: fit, the first step after medical (Calling) not done yet;
 * - <step>_done: that step is done and the next one is not (the last: flown);
 * - returned: handed back to the owner (only here, wherever it was);
 * - in_process (a sum, not a place): Medical slip to flight done.
 *
 * The dashboard keeps its own counts (CompanyReport::overallCounts()).
 */
class PassportPlaces
{
    public function __construct(protected Workflow $workflow) {}

    /**
     * The columns, in report order.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return [
            'total', 'not_started', 'ready_for_medical', 'medical_pending', 'medical_fit',
            ...array_map(fn (string $key) => "{$key}_done", $this->workflow->recordStepKeys()),
            'in_process', 'returned', 'medical_unfit',
        ];
    }

    /**
     * The column names for the CSV, in columns() order.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        return [
            'Total', 'Left over (waiting for agent)', 'Ready for medical', 'Medical slip', 'Medical fit (next step not done)',
            ...array_map(fn (string $label) => "{$label} done", array_values($this->workflow->recordStepLabels())),
            'In process', 'Returned', 'Unfit',
        ];
    }

    /**
     * The SQL condition of each column but total.
     *
     * @return array<string, string>
     */
    public function conditions(): array
    {
        $steps = $this->workflow->recordStepKeys();
        $live = 'passport_entries.current_return_id is null';
        $stage = fn (string $value) => "passport_entries.current_stage = '{$value}'";
        $status = 'passport_entries.stage_status';
        $firstAfterMedical = $steps[0] ?? Workflow::COMPLETED;
        // An approved, not replaced recruitment agent (PassportEntry::currentAgentAssignment()).
        $agent = "exists (select 1 from passport_agent_assignments where passport_agent_assignments.passport_entry_id = passport_entries.id and passport_agent_assignments.status = '".AgentAssignmentStatus::Approved->value."' and passport_agent_assignments.replaced_by_id is null)";

        $conditions = [
            'not_started' => "{$live} and ".$stage(Workflow::PASSPORT)." and not {$agent}",
            'ready_for_medical' => "{$live} and ".$stage(Workflow::PASSPORT)." and {$agent}",
            'medical_pending' => "{$live} and ".$stage('medical')." and coalesce({$status}, '') not in ('fit', 'unfit')",
            'medical_fit' => "{$live} and ((".$stage('medical')." and {$status} = 'fit') or ".$stage($firstAfterMedical).')',
        ];
        foreach ($steps as $index => $key) {
            $conditions["{$key}_done"] = "{$live} and ".$stage($steps[$index + 1] ?? Workflow::COMPLETED);
        }
        $conditions['in_process'] = "{$live} and passport_entries.current_stage <> '".Workflow::PASSPORT."' and not (".$stage('medical')." and {$status} = 'unfit')";
        $conditions['returned'] = 'passport_entries.current_return_id is not null';
        $conditions['medical_unfit'] = "{$live} and ".$stage('medical')." and {$status} = 'unfit'";

        return $conditions;
    }

    /**
     * The SQL aggregates behind columns().
     *
     * @return list<string>
     */
    public function sums(): array
    {
        $conditions = $this->conditions();

        return [
            'count(*) as total',
            ...array_map(fn (string $key, string $condition) => "sum({$condition}) as {$key}", array_keys($conditions), $conditions),
        ];
    }

    /**
     * Keep only the passports of one column (every one for total or none).
     *
     * @param  Builder<PassportEntry>  $query
     * @return Builder<PassportEntry>
     */
    public function where(Builder $query, ?string $place): Builder
    {
        $condition = $place === null ? null : ($this->conditions()[$place] ?? null);

        return $condition === null ? $query : $query->whereRaw("({$condition})");
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\AgentAssignmentStatus;
use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use App\Models\RecruitmentAgent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Groups for passports sent to a processing agent before groups existed (user, 2026-12-15).
 * Passports sent to the same agent on the same date are one group, numbered per agent in date
 * order and named like new ones (Tania_Group_1, …). Only each passport's current assignment
 * (waiting or approved, not replaced) without a group is used; returned and undone ones are
 * skipped. Without --apply it only shows what it would do. Running it again does nothing new.
 */
#[Signature('agent-groups:backfill {--apply : Create the groups (without it, only a preview)}')]
#[Description('Make medical groups for passports sent to a processing agent before groups existed')]
class BackfillAgentGroups extends Command
{
    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        // Each passport's latest waiting or approved assignment that no later one replaced.
        $latest = PassportAgentAssignment::query()
            ->join('passport_entries', 'passport_entries.id', '=', 'passport_agent_assignments.passport_entry_id')
            ->whereNull('passport_entries.deleted_at')
            ->whereIn('passport_agent_assignments.status', [AgentAssignmentStatus::Pending->value, AgentAssignmentStatus::Approved->value])
            ->whereNull('passport_agent_assignments.replaced_by_id')
            ->groupBy('passport_agent_assignments.passport_entry_id')
            ->selectRaw('max(passport_agent_assignments.id) as id');

        $rows = PassportAgentAssignment::query()
            ->whereIn('id', $latest)
            ->whereNull('agent_group_id')
            ->orderBy('assigned_date')->orderBy('id')
            ->get(['id', 'recruitment_agent_id', 'assigned_date']);

        if ($rows->isEmpty()) {
            $this->info('Every sent passport already has a group. Nothing to do.');

            return self::SUCCESS;
        }

        $sends = $rows->groupBy(fn (PassportAgentAssignment $a) => $a->recruitment_agent_id.'|'.$a->assigned_date->toDateString());
        $agents = RecruitmentAgent::query()->whereIn('id', $rows->pluck('recruitment_agent_id')->unique())->pluck('name', 'id');

        // The groups are made inside a transaction to get the real numbers and names; a preview
        // undoes them at the end.
        $preview = [];
        DB::beginTransaction();
        try {
            foreach ($sends as $assignments) {
                $first = $assignments->first();
                $agentId = (int) $first->recruitment_agent_id;
                $date = $first->assigned_date->toDateString();

                $group = AgentGroup::start($agentId, $date, null);
                PassportAgentAssignment::query()->whereIn('id', $assignments->pluck('id'))->update(['agent_group_id' => $group->id]);

                $preview[] = [$group->name, $agents[$agentId] ?? "#{$agentId}", Carbon::parse($date)->format('d-m-Y'), $assignments->count()];
            }
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['Group', 'Processing agent', 'Sent', 'Passports'], $preview);
        $this->line(sprintf('Total: %d groups, %d passports.', count($preview), $rows->count()));
        $this->newLine();
        $apply
            ? $this->info('Groups created. They are on the Medical Groups page.')
            : $this->warn('Preview only: nothing was saved. Run again with --apply to create these groups.');

        return self::SUCCESS;
    }
}

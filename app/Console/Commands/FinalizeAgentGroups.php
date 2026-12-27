<?php

namespace App\Console\Commands;

use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Final medical groups for slips saved before they existed (user, 2026-12-27). Every passport
 * of a not-final group whose agent is approved (returned to its owner too), with a medical slip date moves into a final group:
 * one per old group (user, 2026-12-27: Goodness 25, The Anchor 29, Bangladesh One 39, not one
 * per slip date), dated with its first slip date, numbered in that order. A
 * not-final group left with nothing with the agent is then deleted. Without --apply it only
 * shows what it would do. Running it again does nothing new.
 */
#[Signature('agent-groups:finalize {--apply : Move the passports (without it, only a preview)}')]
#[Description('Move passports that already have a medical slip into final medical groups')]
class FinalizeAgentGroups extends Command
{
    public function handle(): int
    {
        // Its approved agent row (not moved to another agent), returned to its owner or not
        // (user, 2026-12-27: The_Anchor_Final_1 is 30 with the returned one).
        $rows = PassportAgentAssignment::query()->current()
            ->whereHas('group', fn ($q) => $q->where('is_final', false))
            ->whereHas('passportEntry', fn ($q) => $q->whereNotNull('medical_slip_date'))
            ->with(['passportEntry:id,medical_slip_date', 'group:id,name'])
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No passport with a medical slip is left in a not-final group.');

            return self::SUCCESS;
        }

        // One set per old group, the one with the oldest slip first.
        $first = fn ($set) => $set->min(fn (PassportAgentAssignment $a) => $a->passportEntry->medical_slip_date->toDateString());
        $sets = $rows->groupBy('agent_group_id')
            ->sortBy(fn ($set, $groupId) => $first($set).'|'.str_pad((string) $groupId, 10, '0', STR_PAD_LEFT));

        DB::beginTransaction();
        try {
            $table = [];
            $touched = [];
            foreach ($sets as $set) {
                $date = $first($set);
                $group = AgentGroup::start((int) $set->first()->recruitment_agent_id, $date, null, final: true);
                foreach ($set as $assignment) {
                    $touched[] = $assignment->agent_group_id;
                    $from = $assignment->group->name;
                    $assignment->forceFill(['agent_group_id' => $group->id])->saveQuietly();
                    $table[$group->name.'|'.$from] = [$group->name, $date, $from, ($table[$group->name.'|'.$from][3] ?? 0) + 1];
                }
            }
            $before = AgentGroup::query()->whereIn('id', $touched)->pluck('name', 'id');
            AgentGroup::pruneIfEmpty(...array_values(array_unique($touched)));
            $deleted = $before->except(AgentGroup::query()->whereIn('id', $touched)->pluck('id')->all())->values()->all();

            $this->table(['Final group', 'Slip date', 'From group', 'Passports'], array_values($table));
            $this->line('Not-final groups deleted (nothing left with the agent): '.($deleted === [] ? 'none' : implode(', ', $deleted)));

            if ($this->option('apply')) {
                DB::commit();
                $this->info("Moved {$rows->count()} passport(s) into ".count($sets).' final group(s).');
            } else {
                DB::rollBack();
                $this->warn('Preview only. Run again with --apply to do it.');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return self::SUCCESS;
    }
}

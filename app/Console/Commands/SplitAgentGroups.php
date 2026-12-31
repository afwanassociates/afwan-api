<?php

namespace App\Console\Commands;

use App\Models\AgentGroup;
use App\Models\PassportAgentAssignment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Split groups the backfill joined (user, 2026-12-26). agent-groups:backfill put every passport
 * sent to one agent on one date into one group, so two sends that day became one group
 * (Bangladesh_Group_1: 39 at 13:24 and 51 at 13:34). Only those groups (made by the command, no
 * "Sent by") are looked at. Their passports are cut into sends by the time they were sent: a
 * new send starts after a gap of more than SEND_GAP seconds, or when another person sent them.
 * The first send keeps the group; each later one gets a new group with the agent's next number,
 * so groups already printed keep their names. Without --apply it only shows what it would do,
 * for every such group or the ones named. --apply needs the groups named with --group: a send
 * typed in parts minutes apart may still be one bundle (user, 2026-12-26: split only
 * Bangladesh_Group_1, not Goodness_Group_1). Running it again does nothing new.
 */
#[Signature('agent-groups:split {--group=* : Only these groups, by name (needed with --apply)} {--apply : Split the groups (without it, only a preview)}')]
#[Description('Split medical groups the backfill joined, one group per send')]
class SplitAgentGroups extends Command
{
    /** One send saves its passports within seconds; ten minutes apart is another send. */
    public const SEND_GAP = 120;

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        /** @var list<string> $names */
        $names = array_values(array_filter((array) $this->option('group')));
        if ($apply && $names === []) {
            $this->error('Name the groups to split with --group (see the preview first).');

            return self::FAILURE;
        }
        $groups = AgentGroup::query()->whereNull('created_by')->where('is_final', false)
            ->when($names !== [], fn ($q) => $q->whereIn('name', $names))
            ->orderBy('id')->get();
        $unknown = array_diff($names, $groups->pluck('name')->all());
        if ($unknown !== []) {
            $this->error('Not a group made by the backfill: '.implode(', ', $unknown).'.');

            return self::FAILURE;
        }

        $plan = [];
        foreach ($groups as $group) {
            $sends = self::sends($group->assignments()->orderBy('created_at')->orderBy('id')->get());
            if (count($sends) > 1) {
                $plan[] = [$group, $sends];
            }
        }

        if ($plan === []) {
            $this->info('No group holds more than one send. Nothing to do.');

            return self::SUCCESS;
        }

        // The new groups are made inside a transaction to show their real names; a preview
        // undoes them at the end.
        $rows = [];
        DB::beginTransaction();
        try {
            foreach ($plan as [$group, $sends]) {
                foreach ($sends as $i => $send) {
                    $target = $i === 0
                        ? $group
                        : AgentGroup::start($group->recruitment_agent_id, $group->assigned_date->toDateString(), null);
                    if ($i > 0) {
                        PassportAgentAssignment::query()->whereIn('id', $send->pluck('id'))->update(['agent_group_id' => $target->id]);
                    }
                    $rows[] = [
                        $i === 0 ? $group->name : '  → '.$target->name,
                        $group->assigned_date->format('d-m-Y'),
                        $send->first()->created_at->format('H:i').' – '.$send->last()->created_at->format('H:i'),
                        $send->count(),
                        $i === 0 ? 'keeps' : 'new',
                    ];
                }
            }
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['Group', 'Date sent', 'Sent at', 'Passports', ''], $rows);
        $this->newLine();
        $apply
            ? $this->info('Groups split. They are on the Medical Groups page.')
            : $this->warn('Preview only: nothing was saved. Run again with --apply to split these groups.');

        return self::SUCCESS;
    }

    /**
     * The group's passports cut into sends, in the order they were sent.
     *
     * @param  Collection<int, PassportAgentAssignment>  $assignments
     * @return list<Collection<int, PassportAgentAssignment>>
     */
    public static function sends(Collection $assignments): array
    {
        $sends = [];
        $previous = null;
        foreach ($assignments as $a) {
            $newSend = $previous === null
                || $a->assigned_by !== $previous->assigned_by
                || $previous->created_at->diffInSeconds($a->created_at) > self::SEND_GAP;
            if ($newSend) {
                $sends[] = collect();
            }
            $sends[array_key_last($sends)]->push($a);
            $previous = $a;
        }

        return $sends;
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Group names from the agent's first two words (user, 2026-12-26): "The_Group_1" said nothing,
 * "The_Anchor_Group_1" does. Every existing group is renamed; its number stays. An agent whose
 * start an earlier agent already has gets its id added, as for new groups. Down goes back to one
 * word.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename(2);
    }

    public function down(): void
    {
        $this->rename(1);
    }

    /** Renames every group with the first $words words of its agent's name. */
    private function rename(int $words): void
    {
        $agents = DB::table('recruitment_agents')->pluck('name', 'id');
        $groups = DB::table('agent_groups')->orderBy('id')->get(['id', 'recruitment_agent_id', 'group_no']);

        // Agents in the order of their first group: the earlier one keeps the plain start.
        $prefixes = [];
        foreach ($groups as $group) {
            $agentId = (int) $group->recruitment_agent_id;
            if (! isset($prefixes[$agentId])) {
                $base = $this->prefix((string) ($agents[$agentId] ?? ''), $agentId, $words);
                $prefixes[$agentId] = in_array($base, $prefixes, true) ? $base.$agentId : $base;
            }
        }

        DB::transaction(function () use ($groups, $prefixes) {
            // Names are unique: clear them first so a new name never meets an old one.
            foreach ($groups as $group) {
                DB::table('agent_groups')->where('id', $group->id)->update(['name' => "tmp_{$group->id}"]);
            }
            foreach ($groups as $group) {
                DB::table('agent_groups')->where('id', $group->id)->update([
                    'name' => $prefixes[(int) $group->recruitment_agent_id].'_Group_'.$group->group_no,
                ]);
            }
        });
    }

    /** "Tania Trade Overseas ltd" → "Tania_Trade" (2 words) or "Tania" (1); none → "Agent<id>". */
    private function prefix(string $name, int $agentId, int $words): string
    {
        $parts = array_values(array_filter(array_map(
            fn (string $word) => ucfirst(strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $word))),
            preg_split('/[\s.,()]+/', trim($name)) ?: [],
        )));
        if ($words === 1) {
            // The old rule: the first word up to a space, tab, dot, comma or bracket.
            $first = ucfirst(strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', strtok(trim($name), " \t.,(") ?: '')));

            return $first !== '' ? $first : "Agent{$agentId}";
        }

        return $parts ? implode('_', array_slice($parts, 0, $words)) : "Agent{$agentId}";
    }
};

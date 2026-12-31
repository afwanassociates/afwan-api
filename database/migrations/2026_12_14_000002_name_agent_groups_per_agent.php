<?php

use App\Models\AgentGroup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Processing agent wise groups (user, 2026-12-14): each agent's groups are numbered on their own
 * (1, 2, …) and named after the agent, e.g. "tania_group_1". Existing groups are renumbered per
 * agent in the order they were sent, and named.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_groups', function (Blueprint $table) {
            $table->dropUnique(['group_no']);
            $table->string('name', 100)->nullable()->after('id');
        });

        $agents = DB::table('recruitment_agents')->pluck('name', 'id');
        $counts = [];
        // One start per agent; a second agent with the same first word gets its number added.
        $prefixes = [];
        foreach (DB::table('agent_groups')->orderBy('id')->get(['id', 'recruitment_agent_id']) as $row) {
            $agentId = $row->recruitment_agent_id;
            $no = $counts[$agentId] = ($counts[$agentId] ?? 0) + 1;
            if (! isset($prefixes[$agentId])) {
                $base = Str::before(AgentGroup::nameFor((string) ($agents[$agentId] ?? ''), $agentId, 1), '_Group_');
                $prefixes[$agentId] = in_array($base, $prefixes, true) ? $base.$agentId : $base;
            }
            DB::table('agent_groups')->where('id', $row->id)->update([
                'group_no' => $no,
                'name' => "{$prefixes[$agentId]}_Group_{$no}",
            ]);
        }

        Schema::table('agent_groups', function (Blueprint $table) {
            $table->string('name', 100)->nullable(false)->unique()->change();
            $table->unique(['recruitment_agent_id', 'group_no']);
        });
    }

    public function down(): void
    {
        Schema::table('agent_groups', function (Blueprint $table) {
            // The agent's foreign key needs an index of its own once the pair is gone.
            $table->index('recruitment_agent_id');
            $table->dropUnique(['recruitment_agent_id', 'group_no']);
            $table->dropUnique(['name']);
            $table->dropColumn('name');
        });

        // Back to one numbering over every group.
        foreach (DB::table('agent_groups')->orderBy('id')->pluck('id') as $index => $id) {
            DB::table('agent_groups')->where('id', $id)->update(['group_no' => $index + 1]);
        }

        Schema::table('agent_groups', function (Blueprint $table) {
            $table->unique('group_no');
        });
    }
};

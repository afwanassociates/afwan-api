<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A processing agent group (user, 2026-12-13): the passports sent together with "Assign
 * processing agent to many passports", with a printable medical list. Numbered per processing
 * agent and named after it (user, 2026-12-14): "Tania_Group_1", "Tania_Group_2", … Nothing is
 * fillable: groups are made only by App\Models\AgentGroup::start().
 */
class AgentGroup extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'group_no' => 'integer',
            'assigned_date' => 'date',
        ];
    }

    /**
     * A new group with the agent's next number. Call inside a transaction: the lock keeps two
     * groups of one agent sent at once from getting the same number.
     */
    public static function start(int $agentId, string $assignedDate, ?int $userId): self
    {
        $agent = RecruitmentAgent::query()->lockForUpdate()->findOrFail($agentId);
        $group = new self;
        $group->group_no = ((int) static::query()->where('recruitment_agent_id', $agentId)->max('group_no')) + 1;
        $group->name = static::prefixFor($agent->name, $agentId).'_Group_'.$group->group_no;
        $group->recruitment_agent_id = $agentId;
        $group->assigned_date = $assignedDate;
        $group->created_by = $userId;
        $group->save();

        return $group;
    }

    /**
     * The start of this agent's group names. An agent keeps the one its first group got; a new
     * agent whose first word another agent's groups already use (user, 2026-12-15: "Al Amin" and
     * "Al Noor") gets its number added ("Al3"), so names never clash.
     */
    public static function prefixFor(string $agentName, int $agentId): string
    {
        $last = static::query()->where('recruitment_agent_id', $agentId)->latest('id')->value('name');
        if (is_string($last) && preg_match('/^(.+)_Group_\d+$/', $last, $m)) {
            return $m[1];
        }

        $base = static::basePrefix($agentName, $agentId);
        $taken = static::query()->where('recruitment_agent_id', '!=', $agentId)
            ->where('name', 'like', str_replace('_', '\\_', $base).'\\_Group\\_%')->exists();

        return $taken ? $base.$agentId : $base;
    }

    /**
     * "<First word of the agent's name>_Group_<n>", first letter capital, letters and digits
     * only ("Tania Trade Overseas ltd", 1 → "Tania_Group_1"). An agent whose first word has no
     * letter or digit uses "Agent<id>".
     */
    public static function nameFor(string $agentName, int $agentId, int $groupNo): string
    {
        return static::basePrefix($agentName, $agentId)."_Group_{$groupNo}";
    }

    /**
     * "Tania Trade Overseas ltd" → "Tania"; no letter or digit → "Agent<id>".
     */
    protected static function basePrefix(string $agentName, int $agentId): string
    {
        $first = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', strtok(trim($agentName), " \t.,(") ?: ''));

        return ucfirst($first !== '' ? $first : "agent{$agentId}");
    }

    /**
     * @return BelongsTo<RecruitmentAgent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(RecruitmentAgent::class, 'recruitment_agent_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<PassportAgentAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(PassportAgentAssignment::class);
    }
}

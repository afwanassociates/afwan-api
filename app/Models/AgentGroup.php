<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A processing agent group (user, 2026-12-13): the passports sent together with "Assign
 * processing agent to many passports", with a printable medical list. Numbered per processing
 * agent and named after the first two words of its name (user, 2026-12-26; one word before):
 * "Tania_Trade_Group_1", "Tania_Trade_Group_2", … Nothing is
 * fillable: groups are made only by App\Models\AgentGroup::start().
 */
class AgentGroup extends Model
{
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'group_no' => 'integer',
            'is_final' => 'boolean',
            'assigned_date' => 'date',
        ];
    }

    /**
     * A new group with the agent's next number. Call inside a transaction: the lock keeps two
     * groups of one agent sent at once from getting the same number. A final group (user,
     * 2026-12-27: made when the medical slip date is saved) has numbers of its own,
     * "Bangladesh_One_Final_1"; its date is the medical slip date.
     */
    public static function start(int $agentId, string $assignedDate, ?int $userId, bool $final = false): self
    {
        $agent = RecruitmentAgent::query()->lockForUpdate()->findOrFail($agentId);
        $group = new self;
        $group->is_final = $final;
        $group->group_no = ((int) static::withTrashed()->where('recruitment_agent_id', $agentId)->where('is_final', $final)->max('group_no')) + 1;
        $group->name = static::prefixFor($agent->name, $agentId).($final ? '_Final_' : '_Group_').$group->group_no;
        $group->recruitment_agent_id = $agentId;
        $group->assigned_date = $assignedDate;
        $group->created_by = $userId;
        $group->save();

        return $group;
    }

    /**
     * The start of this agent's group names. An agent keeps the one its first group got; a new
     * agent whose first two words another agent's groups already use gets its number added
     * ("Al_Amin3"), so names never clash.
     */
    public static function prefixFor(string $agentName, int $agentId): string
    {
        $last = static::withTrashed()->where('recruitment_agent_id', $agentId)->latest('id')->value('name');
        if (is_string($last) && preg_match('/^(.+)_(Group|Final)_\d+$/', $last, $m)) {
            return $m[1];
        }

        $base = static::basePrefix($agentName, $agentId);
        $taken = static::withTrashed()->where('recruitment_agent_id', '!=', $agentId)
            ->where(fn ($q) => $q->where('name', 'like', str_replace('_', '\\_', $base).'\\_Group\\_%')
                ->orWhere('name', 'like', str_replace('_', '\\_', $base).'\\_Final\\_%'))->exists();

        return $taken ? $base.$agentId : $base;
    }

    /**
     * "<First two words of the agent's name>_Group_<n>" (user, 2026-12-26: "The_Group_1" said
     * nothing), each word first letter capital, letters and digits only ("Tania Trade Overseas
     * ltd", 1 → "Tania_Trade_Group_1"). A one-word name uses that word; a name with no letter or
     * digit uses "Agent<id>".
     */
    public static function nameFor(string $agentName, int $agentId, int $groupNo): string
    {
        return static::basePrefix($agentName, $agentId)."_Group_{$groupNo}";
    }

    /**
     * "Tania Trade Overseas ltd" → "Tania_Trade"; no letter or digit → "Agent<id>".
     */
    public static function basePrefix(string $agentName, int $agentId): string
    {
        $words = array_values(array_filter(array_map(
            fn (string $word) => ucfirst(strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $word))),
            preg_split('/[\s.,()]+/', trim($agentName)) ?: [],
        )));

        return $words ? implode('_', array_slice($words, 0, 2)) : "Agent{$agentId}";
    }

    /**
     * A not-final group goes once no passport of it is with the agent any more (user,
     * 2026-12-27): all moved to final groups, back to office, moved or returned. Its old rows
     * keep their history without a group. Final groups are never deleted.
     */
    public static function pruneIfEmpty(?int ...$ids): void
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return;
        }

        $empty = static::query()->whereIn('id', $ids)->where('is_final', false)
            ->whereDoesntHave('assignments', fn ($q) => $q->withAgent())
            ->pluck('id');
        foreach ($empty as $id) {
            static::deleteGroup($id);
        }
    }

    /** Deletes a group (soft: its number is never given again); its passports' rows stay, without a group. */
    public static function deleteGroup(int $id): void
    {
        PassportAgentAssignment::query()->where('agent_group_id', $id)->update(['agent_group_id' => null]);
        static::query()->whereKey($id)->delete();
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

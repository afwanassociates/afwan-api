<?php

use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * Agent Approvals → Approved agent: agent-wise counts and one agent's rows.
 */
function agentWiseAgent(string $name, string $rl): RecruitmentAgent
{
    $agent = new RecruitmentAgent(['name' => $name, 'rl_number' => $rl]);
    $agent->is_active = true;
    $agent->save();

    return $agent;
}

/** Moves the passport's (factory) approved assignment to $agent. */
function approvedWith(RecruitmentAgent $agent): PassportEntry
{
    $passport = PassportEntry::factory()->create();
    PassportAgentAssignment::query()->where('passport_entry_id', $passport->id)->update(['recruitment_agent_id' => $agent->id]);

    return $passport;
}

it('counts the approved rows per agent and lists one agent at a time', function () {
    $karim = agentWiseAgent('Karim Overseas', 'RL-AW-1');
    $uttara = agentWiseAgent('Uttara Link', 'RL-AW-2');
    $a = approvedWith($karim);
    approvedWith($karim);
    $c = approvedWith($uttara);
    Sanctum::actingAs(User::factory()->operationHead()->create());

    $counts = collect($this->getJson('/api/operation-head/agent-approvals/agents?status=approved')->assertOk()->json('data'))->keyBy('id');
    expect($counts[$karim->id]['count'])->toBe(2)
        ->and($counts[$karim->id]['name'])->toBe('Karim Overseas')
        ->and($counts[$uttara->id]['count'])->toBe(1);

    $ids = collect($this->getJson("/api/operation-head/agent-approvals?status=approved&agent_id={$karim->id}")->assertOk()->json('data'))
        ->pluck('passport.id')->all();
    expect($ids)->toContain($a->id)->not->toContain($c->id)->toHaveCount(2);
});

it('is for the passport managers only', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());

    $this->getJson('/api/operation-head/agent-approvals/agents')->assertForbidden();
});

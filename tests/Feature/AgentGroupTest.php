<?php

use App\Models\AgentGroup;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * Processing agent groups (user, 2026-12-13): each bulk assign send is one numbered group
 * (Group 1, Group 2, …) with a medical list to print.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01 10:00', 'Asia/Dhaka')->utc());
});

it('names the agent group from the agent name', function () {
    expect(AgentGroup::nameFor('Tania Trade Overseas ltd', 4, 2))->toBe('Tania_Group_2')
        ->and(AgentGroup::nameFor('Bangladesh One Overseas Ltd.(1781)', 5, 1))->toBe('Bangladesh_Group_1')
        ->and(AgentGroup::nameFor('M/S. Rahman & Sons', 6, 3))->toBe('Ms_Group_3')
        ->and(AgentGroup::nameFor('...', 7, 1))->toBe('Agent7_Group_1');
});

it('numbers each bulk send as a group and lists its passports for printing', function () {
    $agent = new RecruitmentAgent(['name' => 'Karim Overseas', 'rl_number' => 'RL-1001']);
    $agent->is_active = true;
    $agent->save();
    $reference = Party::factory()->create(['name' => 'Al Madina Travels']);
    $passports = PassportEntry::factory()->withoutAgent()->count(5)
        ->create(['reference_id' => $reference->id, 'passport_received_date' => '2026-03-01']);
    $clerk = User::factory()->dataEntry()->create();
    Sanctum::actingAs($clerk);

    $send = fn (array $ids) => $this->postJson('/api/data-entry/agent-assignments/bulk', [
        'passport_ids' => $ids, 'recruitment_agent_id' => $agent->id, 'assigned_date' => '2026-04-01',
    ])->assertOk();

    $first = $send($passports->take(3)->pluck('id')->all())->assertJsonPath('data.group.group_no', 1)
        ->assertJsonPath('data.group.name', 'Karim_Group_1');
    // The second send: two new passports and one already waiting (skipped, not in the group).
    $second = $send([...$passports->slice(3)->pluck('id')->all(), $passports[0]->id])
        ->assertJsonPath('data.group.group_no', 2)
        ->assertJsonPath('data.group.name', 'Karim_Group_2')
        ->assertJsonCount(1, 'data.skipped');
    // Nothing sent: no group.
    $send([$passports[0]->id])->assertJsonPath('data.group', null);

    $this->getJson('/api/data-entry/agent-groups/'.$first->json('data.group.id'))->assertOk()
        ->assertJsonPath('data.group_no', 1)
        ->assertJsonPath('data.name', 'Karim_Group_1')
        ->assertJsonPath('data.assigned_date', '2026-04-01')
        ->assertJsonPath('data.agent.name', 'Karim Overseas')
        ->assertJsonPath('data.created_by', $clerk->name)
        ->assertJsonPath('data.passports.0.reference', 'Al Madina Travels')
        ->assertJsonPath('data.passports.0.expiry_date', $passports[0]->passport_expiry_date->toDateString())
        ->assertJsonPath('data.passports.0.company', $passports[0]->company?->name)
        ->assertJsonCount(3, 'data.passports');
    $this->getJson('/api/data-entry/agent-groups/'.$second->json('data.group.id'))
        ->assertJsonCount(2, 'data.passports');

    // The list of every group, newest first, to reprint an old one.
    $this->getJson('/api/data-entry/agent-groups')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.group_no', 2)
        ->assertJsonPath('data.0.name', 'Karim_Group_2')
        ->assertJsonPath('data.0.passports_count', 2)
        ->assertJsonPath('data.1.group_no', 1)
        ->assertJsonPath('data.1.passports_count', 3)
        ->assertJsonPath('data.1.agent.name', 'Karim Overseas')
        ->assertJsonPath('data.1.created_by', $clerk->name);

    // Another processing agent: its own numbering and name (user, 2026-12-14).
    $tania = new RecruitmentAgent(['name' => 'Tania Trade Overseas ltd', 'rl_number' => '1761']);
    $tania->is_active = true;
    $tania->save();
    $more = PassportEntry::factory()->withoutAgent()->count(2)->create(['reference_id' => $reference->id, 'passport_received_date' => '2026-03-01']);
    $this->postJson('/api/data-entry/agent-assignments/bulk', [
        'passport_ids' => $more->pluck('id')->all(), 'recruitment_agent_id' => $tania->id, 'assigned_date' => '2026-04-02',
    ])->assertOk()
        ->assertJsonPath('data.group.group_no', 1)
        ->assertJsonPath('data.group.name', 'Tania_Group_1');
    $this->getJson('/api/data-entry/agent-groups')->assertJsonPath('data.0.name', 'Tania_Group_1')
        ->assertJsonPath('data.1.name', 'Karim_Group_2');

    Sanctum::actingAs(User::factory()->accounts()->create());
    $this->getJson('/api/data-entry/agent-groups/'.$first->json('data.group.id'))->assertForbidden();
    $this->getJson('/api/data-entry/agent-groups')->assertForbidden();
});

it('never gives two agents with the same first word the same group name', function () {
    $make = function (string $name, string $rl) {
        $agent = new RecruitmentAgent(['name' => $name, 'rl_number' => $rl]);
        $agent->is_active = true;
        $agent->save();

        return $agent;
    };
    $amin = $make('Al Amin Overseas', 'RL-2001');
    $noor = $make('Al Noor Travels', 'RL-2002');
    $reference = Party::factory()->create();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    $send = function (RecruitmentAgent $agent) use ($reference) {
        $passport = PassportEntry::factory()->withoutAgent()->create(['reference_id' => $reference->id, 'passport_received_date' => '2026-03-01']);

        return $this->postJson('/api/data-entry/agent-assignments/bulk', [
            'passport_ids' => [$passport->id], 'recruitment_agent_id' => $agent->id, 'assigned_date' => '2026-04-01',
        ])->assertOk()->json('data.group.name');
    };

    expect($send($amin))->toBe('Al_Group_1')
        ->and($send($noor))->toBe("Al{$noor->id}_Group_1")
        ->and($send($noor))->toBe("Al{$noor->id}_Group_2")
        ->and($send($amin))->toBe('Al_Group_2');
});

it('makes groups for passports sent before groups existed: one per agent and sent date', function () {
    $agent = new RecruitmentAgent(['name' => 'Tania Trade Overseas ltd', 'rl_number' => '1761']);
    $agent->is_active = true;
    $agent->save();
    $reference = Party::factory()->create();
    $sent = function (string $date, int $count, string $status = 'approved') use ($agent, $reference) {
        foreach (PassportEntry::factory()->withoutAgent()->count($count)->create(['reference_id' => $reference->id]) as $passport) {
            $passport->agentAssignments()->forceCreate([
                'recruitment_agent_id' => $agent->id, 'assigned_date' => $date, 'status' => $status,
            ]);
        }
    };
    $sent('2026-09-24', 3);
    $sent('2026-09-23', 2);
    $sent('2026-09-23', 1, 'pending');
    $sent('2026-09-25', 4, 'returned');

    // Preview: shows the groups, saves nothing.
    $this->artisan('agent-groups:backfill')
        ->expectsTable(['Group', 'Processing agent', 'Sent', 'Passports'], [
            ['Tania_Group_1', 'Tania Trade Overseas ltd', '23-09-2026', 3],
            ['Tania_Group_2', 'Tania Trade Overseas ltd', '24-09-2026', 3],
        ])
        ->expectsOutputToContain('Preview only')
        ->assertSuccessful();
    expect(AgentGroup::query()->count())->toBe(0);

    $this->artisan('agent-groups:backfill --apply')->assertSuccessful();
    expect(AgentGroup::query()->orderBy('group_no')->get()->map(fn ($g) => [$g->name, $g->assigned_date->toDateString(), $g->assignments()->count()])->all())
        ->toBe([['Tania_Group_1', '2026-09-23', 3], ['Tania_Group_2', '2026-09-24', 3]]);

    // Again: nothing new.
    $this->artisan('agent-groups:backfill --apply')->expectsOutputToContain('Nothing to do')->assertSuccessful();
    expect(AgentGroup::query()->count())->toBe(2);
});

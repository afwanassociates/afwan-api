<?php

use App\Models\AgentGroup;
use App\Models\Party;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Processing agent groups (user, 2026-12-13): each bulk assign send is one numbered group
 * (Group 1, Group 2, …) with a medical list to print.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01 10:00', 'Asia/Dhaka')->utc());
});

it('names the agent group from the agent name', function () {
    expect(AgentGroup::nameFor('Tania Trade Overseas ltd', 4, 2))->toBe('Tania_Trade_Group_2')
        ->and(AgentGroup::nameFor('Bangladesh One Overseas Ltd.(1781)', 5, 1))->toBe('Bangladesh_One_Group_1')
        ->and(AgentGroup::nameFor('M/S. Rahman & Sons', 6, 3))->toBe('Ms_Rahman_Group_3')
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
        ->assertJsonPath('data.group.name', 'Karim_Overseas_Group_1');
    // The second send: two new passports and one already waiting (skipped, not in the group).
    $second = $send([...$passports->slice(3)->pluck('id')->all(), $passports[0]->id])
        ->assertJsonPath('data.group.group_no', 2)
        ->assertJsonPath('data.group.name', 'Karim_Overseas_Group_2')
        ->assertJsonCount(1, 'data.skipped');
    // Nothing sent: no group.
    $send([$passports[0]->id])->assertJsonPath('data.group', null);

    $this->getJson('/api/data-entry/agent-groups/'.$first->json('data.group.id'))->assertOk()
        ->assertJsonPath('data.group_no', 1)
        ->assertJsonPath('data.name', 'Karim_Overseas_Group_1')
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
        ->assertJsonPath('data.0.name', 'Karim_Overseas_Group_2')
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
        ->assertJsonPath('data.group.name', 'Tania_Trade_Group_1');
    $this->getJson('/api/data-entry/agent-groups')->assertJsonPath('data.0.name', 'Tania_Trade_Group_1')
        ->assertJsonPath('data.1.name', 'Karim_Overseas_Group_2');

    Sanctum::actingAs(User::factory()->accounts()->create());
    $this->getJson('/api/data-entry/agent-groups/'.$first->json('data.group.id'))->assertForbidden();
    $this->getJson('/api/data-entry/agent-groups')->assertForbidden();
});

it('never gives two agents with the same first two words the same group name', function () {
    $make = function (string $name, string $rl) {
        $agent = new RecruitmentAgent(['name' => $name, 'rl_number' => $rl]);
        $agent->is_active = true;
        $agent->save();

        return $agent;
    };
    $amin = $make('Al Amin Overseas', 'RL-2001');
    $noor = $make('Al Amin Travels', 'RL-2002');
    $reference = Party::factory()->create();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    $send = function (RecruitmentAgent $agent) use ($reference) {
        $passport = PassportEntry::factory()->withoutAgent()->create(['reference_id' => $reference->id, 'passport_received_date' => '2026-03-01']);

        return $this->postJson('/api/data-entry/agent-assignments/bulk', [
            'passport_ids' => [$passport->id], 'recruitment_agent_id' => $agent->id, 'assigned_date' => '2026-04-01',
        ])->assertOk()->json('data.group.name');
    };

    expect($send($amin))->toBe('Al_Amin_Group_1')
        ->and($send($noor))->toBe("Al_Amin{$noor->id}_Group_1")
        ->and($send($noor))->toBe("Al_Amin{$noor->id}_Group_2")
        ->and($send($amin))->toBe('Al_Amin_Group_2');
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
            ['Tania_Trade_Group_1', 'Tania Trade Overseas ltd', '23-09-2026', 3],
            ['Tania_Trade_Group_2', 'Tania Trade Overseas ltd', '24-09-2026', 3],
        ])
        ->expectsOutputToContain('Preview only')
        ->assertSuccessful();
    expect(AgentGroup::query()->count())->toBe(0);

    $this->artisan('agent-groups:backfill --apply')->assertSuccessful();
    expect(AgentGroup::query()->orderBy('group_no')->get()->map(fn ($g) => [$g->name, $g->assigned_date->toDateString(), $g->assignments()->count()])->all())
        ->toBe([['Tania_Trade_Group_1', '2026-09-23', 3], ['Tania_Trade_Group_2', '2026-09-24', 3]]);

    // Again: nothing new.
    $this->artisan('agent-groups:backfill --apply')->expectsOutputToContain('Nothing to do')->assertSuccessful();
    expect(AgentGroup::query()->count())->toBe(2);
});

it('counts and prints only the passports still with the agent (user, 2026-12-26)', function () {
    $agent = new RecruitmentAgent(['name' => 'Karim Overseas', 'rl_number' => 'RL-1001']);
    $agent->is_active = true;
    $agent->save();
    $reference = Party::factory()->create();
    $passports = PassportEntry::factory()->withoutAgent()->count(5)
        ->create(['reference_id' => $reference->id, 'passport_received_date' => '2026-03-01']);
    $clerk = User::factory()->dataEntry()->create();
    Sanctum::actingAs($clerk);
    $group = $this->postJson('/api/data-entry/agent-assignments/bulk', [
        'passport_ids' => $passports->pluck('id')->all(), 'recruitment_agent_id' => $agent->id, 'assigned_date' => '2026-04-01',
    ])->assertOk()->json('data.group.id');

    $assignment = fn (int $i) => PassportAgentAssignment::query()->where('passport_entry_id', $passports[$i]->id)->firstOrFail();
    // One approved, one still waiting: both with the agent.
    $assignment(0)->forceFill(['status' => 'approved'])->save();
    // Undone, returned for correction, returned to its owner: no longer with the agent.
    $assignment(2)->forceFill(['status' => 'removed'])->save();
    $assignment(3)->forceFill(['status' => 'returned'])->save();
    $assignment(4)->forceFill(['status' => 'approved'])->save();
    $returnId = DB::table('passport_returns')->insertGetId([
        'passport_entry_id' => $passports[4]->id, 'return_date' => '2026-04-10', 'receiver_name' => 'Owner',
        'receiver_phone' => '01712345678', 'stage' => 'medical', 'returned_by' => $clerk->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $passports[4]->forceFill(['current_return_id' => $returnId])->save();

    $this->getJson('/api/data-entry/agent-groups')
        ->assertJsonPath('data.0.passports_count', 2)
        ->assertJsonPath('data.0.sent_count', 5);
    $this->getJson("/api/data-entry/agent-groups/{$group}")
        ->assertJsonCount(2, 'data.passports')
        ->assertJsonPath('data.passports.*.id', [$passports[0]->id, $passports[1]->id]);

    // Where each passport is now, per group row and on the group page (user, 2026-12-26).
    $passports[0]->forceFill(['medical_slip_date' => '2026-04-05'])->save();
    $this->getJson('/api/data-entry/agent-groups')->assertJsonPath('data.0.breakdown', [
        ['status' => 'returned', 'label' => 'Returned to owner', 'count' => 1],
        ['status' => 'back_to_office', 'label' => 'Back to office', 'count' => 1],
        ['status' => 'correction', 'label' => 'Returned for correction', 'count' => 1],
        ['status' => 'slip_issued', 'label' => 'Medical slip issued', 'count' => 1],
        ['status' => 'agent_approval', 'label' => 'Agent waiting approval', 'count' => 1],
    ]);
    $page = $this->getJson("/api/data-entry/agent-groups/{$group}/passports")->assertOk()
        ->assertJsonCount(5, 'data.passports')
        ->assertJsonPath('data.name', 'Karim_Overseas_Group_1');
    $row = fn (int $i) => collect($page->json('data.passports'))->firstWhere('id', $passports[$i]->id);
    expect($row(0)['status'])->toBe('slip_issued')
        ->and($row(0)['can_send_back'])->toBeFalse()
        ->and($row(0)['send_back_blocker'])->toContain('medical slip')
        // Waiting for agent approval: not undone (it was never approved).
        ->and($row(1)['status'])->toBe('agent_approval')
        ->and($row(1)['can_send_back'])->toBeFalse()
        ->and($row(2)['status_label'])->toBe('Back to office')
        ->and($row(4)['status'])->toBe('returned')
        // Returned or not, the step it is at (user, 2026-12-26).
        ->and($row(4)['latest_status']['status'])->not->toBe('returned')
        ->and($row(4)['latest_status']['text'])->not->toContain('Returned on')
        ->and($row(0)['latest_status']['text'])->toBeString();

    // An approved one without a slip can be sent back; once asked it waits for approval.
    $assignment(1)->forceFill(['status' => 'approved'])->save();
    $row = fn () => collect($this->getJson("/api/data-entry/agent-groups/{$group}/passports")->json('data.passports'))->firstWhere('id', $passports[1]->id);
    expect($row()['status'])->toBe('waiting_slip')->and($row()['can_send_back'])->toBeTrue();
    $this->postJson('/api/data-entry/agent-undo-requests/bulk', ['passport_ids' => [$passports[1]->id], 'reason' => 'Back to office'])
        ->assertOk()->assertJsonCount(1, 'data.updated');
    expect($row()['status'])->toBe('undo_waiting')->and($row()['can_send_back'])->toBeFalse();
});

it('splits groups the backfill joined into one group per send (user, 2026-12-26)', function () {
    $agent = new RecruitmentAgent(['name' => 'Bangladesh One Overseas Ltd.', 'rl_number' => '1781']);
    $agent->is_active = true;
    $agent->save();
    $reference = Party::factory()->create();
    [$clerk, $other] = User::factory()->dataEntry()->count(2)->create();
    $sent = function (string $time, int $count, User $by, string $date = '2026-12-10') use ($agent, $reference) {
        foreach (PassportEntry::factory()->withoutAgent()->count($count)->create(['reference_id' => $reference->id]) as $i => $passport) {
            $passport->agentAssignments()->forceCreate([
                'recruitment_agent_id' => $agent->id, 'assigned_date' => $date, 'status' => 'approved', 'assigned_by' => $by->id,
                'created_at' => Carbon::parse("{$date} {$time}")->addSeconds($i), 'updated_at' => now(),
            ]);
        }
    };
    // 10 Dec: 3 at 13:24, 2 at 13:34 (another send), 1 at 13:34 by another person.
    $sent('13:24:00', 3, $clerk);
    $sent('13:34:00', 2, $clerk);
    $sent('13:34:10', 1, $other);
    // 12 Dec: one send that crosses a minute; stays whole.
    $sent('11:56:58', 4, $clerk, '2026-12-12');
    $this->artisan('agent-groups:backfill --apply')->assertSuccessful();
    expect(AgentGroup::query()->pluck('name')->all())->toBe(['Bangladesh_One_Group_1', 'Bangladesh_One_Group_2']);

    // A preview changes nothing.
    $this->artisan('agent-groups:split')->assertSuccessful();
    expect(AgentGroup::query()->count())->toBe(2);

    // Applying needs the groups named; an unknown or sent-by-a-person group is refused.
    $this->artisan('agent-groups:split --apply')->assertFailed();
    $this->artisan('agent-groups:split --apply --group=Nobody_Group_1')->assertFailed();
    expect(AgentGroup::query()->count())->toBe(2);

    $this->artisan('agent-groups:split --apply --group=Bangladesh_One_Group_1')->assertSuccessful();
    $count = fn (string $name) => AgentGroup::query()->where('name', $name)->firstOrFail()->assignments()->count();
    // The first send keeps the group; later ones get the next numbers; printed names stay.
    expect($count('Bangladesh_One_Group_1'))->toBe(3)
        ->and($count('Bangladesh_One_Group_2'))->toBe(4)
        ->and($count('Bangladesh_One_Group_3'))->toBe(2)
        ->and($count('Bangladesh_One_Group_4'))->toBe(1)
        ->and(AgentGroup::query()->where('name', 'Bangladesh_One_Group_3')->value('assigned_date')->toDateString())->toBe('2026-12-10');

    // Again: nothing new.
    $this->artisan('agent-groups:split --apply --group=Bangladesh_One_Group_1')->assertSuccessful();
    expect(AgentGroup::query()->count())->toBe(4);
});

it('renames the existing groups with the first two words of the agent name, and back (user, 2026-12-26)', function () {
    $make = function (string $name, string $rl) {
        $agent = new RecruitmentAgent(['name' => $name, 'rl_number' => $rl]);
        $agent->is_active = true;
        $agent->save();

        return $agent->id;
    };
    $anchor = $make('The Anchor Care Global Migration & Consultant Ltd.', '1765');
    $bangladesh = $make('Bangladesh One Overseas Ltd.(1781)', '1781');
    $twin = $make('The Anchor Travels', '1999');
    $rows = [[$anchor, 1, 'The_Group_1'], [$bangladesh, 1, 'Bangladesh_Group_1'], [$bangladesh, 2, 'Bangladesh_Group_2'], [$twin, 1, "The{$twin}_Group_1"]];
    foreach ($rows as [$agentId, $no, $name]) {
        DB::table('agent_groups')->insert(['name' => $name, 'group_no' => $no, 'recruitment_agent_id' => $agentId, 'assigned_date' => '2026-12-10']);
    }
    $migration = require database_path('migrations/2026_12_26_000001_name_agent_groups_with_two_words.php');

    $migration->up();
    expect(AgentGroup::query()->orderBy('id')->pluck('name')->all())
        ->toBe(['The_Anchor_Group_1', 'Bangladesh_One_Group_1', 'Bangladesh_One_Group_2', "The_Anchor{$twin}_Group_1"]);

    // The next send goes on with the new name.
    expect(AgentGroup::prefixFor('Bangladesh One Overseas Ltd.(1781)', $bangladesh))->toBe('Bangladesh_One');

    $migration->down();
    expect(AgentGroup::query()->orderBy('id')->pluck('name')->all())
        ->toBe(['The_Group_1', 'Bangladesh_Group_1', 'Bangladesh_Group_2', "The{$twin}_Group_1"]);
});

/** Sends passports to an agent in one group and approves them; returns [agent, passports, group id]. */
function sentAndApproved(string $agentName, int $count, string $rl = 'RL-3001'): array
{
    $agent = RecruitmentAgent::query()->where('name', $agentName)->first();
    if ($agent === null) {
        $agent = new RecruitmentAgent(['name' => $agentName, 'rl_number' => $rl]);
        $agent->is_active = true;
        $agent->save();
    }
    $passports = PassportEntry::factory()->withoutAgent()->count($count)
        ->create(['reference_id' => Party::factory()->create()->id, 'passport_received_date' => '2026-03-01']);
    $group = test()->postJson('/api/data-entry/agent-assignments/bulk', [
        'passport_ids' => $passports->pluck('id')->all(), 'recruitment_agent_id' => $agent->id, 'assigned_date' => '2026-04-01',
    ])->assertOk()->json('data.group.id');
    PassportAgentAssignment::query()->whereIn('passport_entry_id', $passports->pluck('id'))->update(['status' => 'approved']);

    return [$agent, $passports, $group];
}

it('saves the slip of ticked passports as one final group; the sent group goes when empty (user, 2026-12-27)', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    [$agent, $passports, $sent] = sentAndApproved('Bangladesh One Overseas Ltd.', 4);
    $groupOf = fn (PassportEntry $p) => PassportAgentAssignment::query()->where('passport_entry_id', $p->id)->value('agent_group_id');

    $first = $this->postJson('/api/data-entry/medical-slips/bulk', [
        'passport_ids' => [$passports[0]->id, $passports[1]->id], 'medical_slip_date' => '2026-04-20',
    ])->assertOk()->assertJsonPath('data.group.name', 'Bangladesh_One_Final_1')->assertJsonPath('data.count', 2);
    $final = AgentGroup::query()->findOrFail($first->json('data.group.id'));
    expect($final->is_final)->toBeTrue()
        ->and($final->assigned_date->toDateString())->toBe('2026-04-20')
        ->and($groupOf($passports[0]))->toBe($final->id)
        ->and($passports[0]->fresh()->medical_slip_date->toDateString())->toBe('2026-04-20')
        // Two still with the agent: the sent group stays.
        ->and(AgentGroup::query()->whereKey($sent)->exists())->toBeTrue();

    // Same date again: a new final group every save; the sent group is now empty and goes.
    $this->postJson('/api/data-entry/medical-slips/bulk', [
        'passport_ids' => [$passports[2]->id, $passports[3]->id], 'medical_slip_date' => '2026-04-20',
    ])->assertOk()->assertJsonPath('data.group.name', 'Bangladesh_One_Final_2');
    expect(AgentGroup::query()->whereKey($sent)->exists())->toBeFalse();

    // The next send keeps its own numbers.
    [, , $next] = sentAndApproved('Bangladesh One Overseas Ltd.', 1);
    expect(AgentGroup::query()->find($next)->name)->toBe('Bangladesh_One_Group_2');

    $this->getJson('/api/data-entry/agent-groups')->assertJsonPath('data.0.is_final', false)
        ->assertJsonPath('data.1.is_final', true)->assertJsonPath('data.1.passports_count', 2);
});

it('refuses a bulk slip for two agents, an existing slip or no approved agent', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    [, $one] = sentAndApproved('Karim Overseas', 1);
    [, $two] = sentAndApproved('Tania Trade', 1, 'RL-3002');

    $this->postJson('/api/data-entry/medical-slips/bulk', ['passport_ids' => [$one[0]->id, $two[0]->id], 'medical_slip_date' => '2026-04-20'])
        ->assertUnprocessable()->assertJsonValidationErrors(['passport_ids' => 'one processing agent']);

    $this->postJson('/api/data-entry/medical-slips/bulk', ['passport_ids' => [$one[0]->id], 'medical_slip_date' => '2026-04-20'])->assertOk();
    $this->postJson('/api/data-entry/medical-slips/bulk', ['passport_ids' => [$one[0]->id], 'medical_slip_date' => '2026-04-21'])
        ->assertUnprocessable()->assertJsonValidationErrors(['passport_ids' => 'already has a medical slip']);

    PassportAgentAssignment::query()->where('passport_entry_id', $two[0]->id)->update(['status' => 'pending']);
    $this->postJson('/api/data-entry/medical-slips/bulk', ['passport_ids' => [$two[0]->id], 'medical_slip_date' => '2026-04-20'])
        ->assertUnprocessable()->assertJsonValidationErrors(['passport_ids' => 'no approved processing agent']);
    expect(AgentGroup::query()->where('is_final', true)->count())->toBe(1);
});

it('a clearing of the slip takes the passport out of its final group, which stays', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    [, $passports] = sentAndApproved('Karim Overseas', 2);
    $final = $this->postJson('/api/data-entry/medical-slips/bulk', ['passport_ids' => [$passports[0]->id, $passports[1]->id], 'medical_slip_date' => '2026-04-20'])
        ->assertOk()->json('data.group.id');
    Sanctum::actingAs(User::factory()->operationHead()->create());

    $this->patchJson("/api/data-entry/passports/{$passports[0]->id}/medical-slip", ['medical_slip_date' => null])->assertOk();
    $this->patchJson("/api/data-entry/passports/{$passports[1]->id}/medical-slip", ['medical_slip_date' => null])->assertOk();

    expect(PassportAgentAssignment::query()->where('agent_group_id', $final)->count())->toBe(0)
        ->and(AgentGroup::query()->whereKey($final)->exists())->toBeTrue();
    $this->deleteJson("/api/data-entry/agent-groups/{$final}")->assertUnprocessable();
});

it('deletes a not-final group only when nothing of it is with the agent; back to office empties it', function () {
    $clerk = User::factory()->dataEntry()->create();
    Sanctum::actingAs($clerk);
    [, $passports, $sent] = sentAndApproved('Karim Overseas', 2);

    $this->deleteJson("/api/data-entry/agent-groups/{$sent}")->assertUnprocessable();

    // Undo approved (back to office) for one: the group stays; for the last: it goes.
    PassportAgentAssignment::query()->where('passport_entry_id', $passports[0]->id)->firstOrFail()->forceFill(['status' => 'removed'])->save();
    expect(AgentGroup::query()->whereKey($sent)->exists())->toBeTrue();
    PassportAgentAssignment::query()->where('passport_entry_id', $passports[1]->id)->firstOrFail()->forceFill(['status' => 'removed'])->save();
    expect(AgentGroup::query()->whereKey($sent)->exists())->toBeFalse()
        ->and(PassportAgentAssignment::query()->whereNotNull('agent_group_id')->count())->toBe(0);
    $this->getJson("/api/data-entry/agent-groups/{$sent}/passports")->assertNotFound();

    // A group left empty some other way can be deleted by hand.
    [, $more, $other] = sentAndApproved('Karim Overseas', 1);
    PassportAgentAssignment::query()->where('passport_entry_id', $more[0]->id)->update(['status' => 'removed']);
    $this->deleteJson("/api/data-entry/agent-groups/{$other}")->assertOk();
    expect(AgentGroup::query()->whereKey($other)->exists())->toBeFalse();
});

it('moves passports that already had a slip into one final group per old group (user, 2026-12-27)', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    [, $passports, $sent] = sentAndApproved('Bangladesh One Overseas Ltd.', 4);
    // Slips saved before final groups existed.
    PassportEntry::query()->whereIn('id', [$passports[0]->id, $passports[1]->id])->update(['medical_slip_date' => '2026-04-10']);
    PassportEntry::query()->whereKey($passports[2]->id)->update(['medical_slip_date' => '2026-04-12']);

    // Returned to its owner after its slip: it goes into the final group too.
    $returner = User::factory()->dataEntry()->create();
    $returnId = DB::table('passport_returns')->insertGetId([
        'passport_entry_id' => $passports[1]->id, 'return_date' => '2026-04-15', 'receiver_name' => 'Owner',
        'receiver_phone' => '01712345678', 'stage' => 'medical', 'returned_by' => $returner->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    PassportEntry::query()->whereKey($passports[1]->id)->update(['current_return_id' => $returnId]);

    $this->artisan('agent-groups:finalize')->expectsOutputToContain('Preview only')->assertSuccessful();
    expect(AgentGroup::query()->where('is_final', true)->count())->toBe(0);

    $this->artisan('agent-groups:finalize --apply')->assertSuccessful();
    $count = fn (string $name) => PassportAgentAssignment::query()->whereHas('group', fn ($q) => $q->where('name', $name))->count();
    // Two slip dates, one old group (one of them returned): one final group, dated with the first slip.
    expect($count('Bangladesh_One_Final_1'))->toBe(3)
        ->and(AgentGroup::query()->where('name', 'Bangladesh_One_Final_1')->value('assigned_date')->toDateString())->toBe('2026-04-10')
        ->and($count('Bangladesh_One_Group_1'))->toBe(1);

    // The last one gets its slip too: the sent group then goes; running again does nothing.
    PassportEntry::query()->whereKey($passports[3]->id)->update(['medical_slip_date' => '2026-04-12']);
    $this->artisan('agent-groups:finalize --apply')->assertSuccessful();
    expect(AgentGroup::query()->whereKey($sent)->exists())->toBeFalse();
    $this->artisan('agent-groups:finalize --apply')->expectsOutputToContain('No passport')->assertSuccessful();
});

it('saves a slip date per passport into one final group, shown as a date range (user, 2026-12-27)', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    [, $passports] = sentAndApproved('Karim Overseas', 3);

    $this->postJson('/api/data-entry/medical-slips/bulk', ['slips' => [
        ['passport_id' => $passports[0]->id, 'medical_slip_date' => '2026-04-21'],
        ['passport_id' => $passports[1]->id, 'medical_slip_date' => '2026-04-20'],
        ['passport_id' => $passports[2]->id, 'medical_slip_date' => '2026-04-21'],
    ]])->assertOk()->assertJsonPath('data.group.name', 'Karim_Overseas_Final_1')->assertJsonPath('data.count', 3);

    expect($passports[1]->fresh()->medical_slip_date->toDateString())->toBe('2026-04-20')
        ->and($passports[0]->fresh()->medical_slip_date->toDateString())->toBe('2026-04-21')
        ->and(AgentGroup::query()->where('is_final', true)->value('assigned_date')->toDateString())->toBe('2026-04-20');
    $this->getJson('/api/data-entry/agent-groups')
        ->assertJsonPath('data.0.slip_date_from', '2026-04-20')
        ->assertJsonPath('data.0.slip_date_to', '2026-04-21');

    $this->postJson('/api/data-entry/medical-slips/bulk', ['slips' => [['passport_id' => $passports[0]->id]]])
        ->assertUnprocessable()->assertJsonValidationErrors('slips.0.medical_slip_date');
});

it('adds later slips to an existing final group of the same agent (user, 2026-12-31)', function () {
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    [, $passports] = sentAndApproved('Bangladesh One Overseas Ltd.', 4);
    [, $others] = sentAndApproved('Tania Overseas', 1, 'RL-3002');
    $first = $this->postJson('/api/data-entry/medical-slips/bulk', [
        'passport_ids' => [$passports[0]->id, $passports[1]->id], 'medical_slip_date' => '2026-04-20',
    ])->assertOk()->json('data.group');

    // The final groups of the ticked passports' agent: only its own.
    $this->getJson('/api/data-entry/medical-slips/final-groups?'.http_build_query(['passport_ids' => [$passports[2]->id]]))
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0', ['id' => $first['id'], 'name' => 'Bangladesh_One_Final_1', 'passports_count' => 2, 'slip_date_from' => '2026-04-20', 'slip_date_to' => '2026-04-20']);

    // Two days later: into the same final group, no new one.
    $this->postJson('/api/data-entry/medical-slips/bulk', [
        'passport_ids' => [$passports[2]->id], 'medical_slip_date' => '2026-04-22', 'final_group_id' => $first['id'],
    ])->assertOk()->assertJsonPath('data.group.id', $first['id'])->assertJsonPath('data.added_to_existing', true);
    expect(PassportAgentAssignment::query()->where('passport_entry_id', $passports[2]->id)->value('agent_group_id'))->toBe($first['id'])
        ->and(AgentGroup::query()->where('is_final', true)->count())->toBe(1)
        ->and(AgentGroup::query()->find($first['id'])->assigned_date->toDateString())->toBe('2026-04-20');

    // Another agent's final group is refused; nothing is saved.
    $this->postJson('/api/data-entry/medical-slips/bulk', [
        'passport_ids' => [$others[0]->id], 'medical_slip_date' => '2026-04-22', 'final_group_id' => $first['id'],
    ])->assertUnprocessable()->assertJsonValidationErrors('final_group_id');
    expect($others[0]->fresh()->medical_slip_date)->toBeNull();
});

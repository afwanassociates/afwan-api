<?php

use App\Enums\AgentAssignmentStatus;
use App\Models\PassportActivity;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Data entry ticks passports on Ready for Medical (one or many) and asks to undo their
 * approved agents with one reason; the operations head ticks the requests and approves them
 * (back to Waiting for Agent), or rejects one with a reason (the agent stays).
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01 10:00', 'Asia/Dhaka')->utc());
});

/** @param  list<PassportEntry>  $passports */
function askUndo(array $passports, string $reason = 'Wrong agent picked'): TestResponse
{
    return test()->postJson('/api/data-entry/agent-undo-requests/bulk', [
        'passport_ids' => array_map(fn (PassportEntry $p) => $p->id, $passports),
        'reason' => $reason,
    ]);
}

/** @param  list<PassportEntry>  $passports */
function approveUndo(array $passports): TestResponse
{
    return test()->postJson('/api/operation-head/agent-undo-requests/bulk-approve', [
        'ids' => array_map(fn (PassportEntry $p) => currentAssignment($p)->id, $passports),
    ]);
}

/** A passport (no medical slip) with one approved agent. */
function undoRequestPassport(): PassportEntry
{
    return PassportEntry::factory()->create(['passport_received_date' => '2026-03-01']);
}

function currentAssignment(PassportEntry $passport): PassportAgentAssignment
{
    return PassportAgentAssignment::query()->where('passport_entry_id', $passport->id)->sole();
}

it('data entry asks, the operations head approves: back to Waiting for Agent', function () {
    $passport = undoRequestPassport();
    $clerk = User::factory()->dataEntry()->create();
    Sanctum::actingAs($clerk);

    askUndo([$passport])->assertOk()->assertJsonCount(1, 'data.updated')->assertJsonCount(0, 'data.skipped');

    $row = currentAssignment($passport);
    expect($row->status)->toBe(AgentAssignmentStatus::Approved)
        ->and($row->undo_reason)->toBe('Wrong agent picked')
        ->and($row->undo_requested_by)->toBe($clerk->id);

    // Still approved until the operations head decides; the list shows the request.
    $this->getJson("/api/data-entry/passports/{$passport->id}")
        ->assertJsonPath('data.agent_status', 'approved')
        ->assertJsonPath('data.agent_undo.reason', 'Wrong agent picked');

    $head = User::factory()->operationHead()->create();
    Sanctum::actingAs($head);
    $this->getJson('/api/operation-head/agent-approvals/summary')->assertJsonPath('data.undo_requests', 1);
    $this->getJson('/api/operation-head/agent-undo-requests')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.passport.id', $passport->id)
        ->assertJsonPath('data.0.undo_requested_by.id', $clerk->id)
        ->assertJsonPath('data.0.can.decide_undo', true);

    approveUndo([$passport])->assertOk()->assertJsonCount(1, 'data.updated');

    $row = currentAssignment($passport);
    expect($row->status)->toBe(AgentAssignmentStatus::Removed)
        ->and($row->removed_by)->toBe($head->id)
        ->and($row->undo_requested_by)->toBe($clerk->id);

    // Back to Waiting for Agent: no agent, listed on that tab, and the counts follow.
    $this->getJson("/api/data-entry/passports/{$passport->id}")
        ->assertJsonPath('data.agent_status', 'none')
        ->assertJsonPath('data.recruitment_agent', null)
        ->assertJsonPath('data.agent_undo', null);
    $this->getJson('/api/data-entry/passports?agent_status=none')->assertJsonPath('data.0.id', $passport->id);
    $this->getJson('/api/operation-head/agent-approvals/summary')->assertJsonPath('data.undo_requests', 0);

    expect(PassportActivity::query()->where('passport_entry_id', $passport->id)->pluck('action')->all())
        ->toContain('agent_undo_request', 'agent_undo_approve');

    // Data entry assigns an agent again, as for a new passport.
    Sanctum::actingAs($clerk);
    $this->postJson("/api/data-entry/passports/{$passport->id}/agent-assignments", [
        'recruitment_agent_id' => $row->recruitment_agent_id,
        'assigned_date' => '2026-04-20',
    ])->assertCreated();
});

it('asks for many at once with one reason; the ones that cannot be are skipped', function () {
    $a = undoRequestPassport();
    $b = undoRequestPassport();
    $withSlip = PassportEntry::factory()->withMedicalSlip('2026-04-01')->create(['passport_received_date' => '2026-03-01']);
    Sanctum::actingAs(User::factory()->dataEntry()->create());

    askUndo([$a, $b], '')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason' => 'Enter why the agents should be undone.']);

    askUndo([$a, $b, $withSlip], 'Wrong agent for this batch')
        ->assertOk()
        ->assertJsonCount(2, 'data.updated')
        ->assertJsonCount(1, 'data.skipped')
        ->assertJsonPath('data.skipped.0.id', $withSlip->id)
        ->assertJsonPath('data.skipped.0.reason', 'The medical slip is already issued with this agent. Change the agent instead.');

    expect(currentAssignment($a)->undo_reason)->toBe('Wrong agent for this batch')
        ->and(currentAssignment($b)->undo_requested_at)->not->toBeNull();

    // Asked again: skipped, one request at a time.
    askUndo([$a])
        ->assertOk()
        ->assertJsonPath('data.skipped.0.reason', 'An undo of this agent is already waiting for the Operations Head.');
});

it('the operations head approves many at once; ones no longer waiting are skipped', function () {
    $a = undoRequestPassport();
    $b = undoRequestPassport();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    askUndo([$a, $b])->assertOk();

    Sanctum::actingAs(User::factory()->operationHead()->create());
    approveUndo([$a, $b])->assertOk()->assertJsonCount(2, 'data.updated');

    expect(currentAssignment($a)->status)->toBe(AgentAssignmentStatus::Removed)
        ->and(currentAssignment($b)->status)->toBe(AgentAssignmentStatus::Removed);

    approveUndo([$a])
        ->assertOk()
        ->assertJsonPath('data.skipped.0.reason', 'This undo request is not waiting for approval any more.');
});

it('only the passport managers approve', function () {
    $passport = undoRequestPassport();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    askUndo([$passport])->assertOk();

    approveUndo([$passport])->assertForbidden();
    expect(currentAssignment($passport)->status)->toBe(AgentAssignmentStatus::Approved);
});

it('the operations head rejects one with a reason: the agent stays approved', function () {
    $passport = undoRequestPassport();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    askUndo([$passport], 'Wrong agent')->assertOk();

    Sanctum::actingAs(User::factory()->operationHead()->create());
    $id = currentAssignment($passport)->id;
    $this->postJson("/api/operation-head/agent-undo-requests/{$id}/reject", ['reason' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason' => 'Enter why the undo is rejected.']);
    $this->postJson("/api/operation-head/agent-undo-requests/{$id}/reject", ['reason' => 'Agent is right'])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.undo_requested_at', null);

    expect(currentAssignment($passport)->isCurrent())->toBeTrue();
    expect(PassportActivity::query()->where('action', 'agent_undo_reject')->sole()->remarks)->toBe('Agent is right');
});

it('is asked by data entry only', function () {
    $passport = undoRequestPassport();

    foreach (['operationHead', 'admin', 'accounts'] as $role) {
        Sanctum::actingAs(User::factory()->{$role}()->create());
        askUndo([$passport])->assertForbidden();
    }
    expect(currentAssignment($passport)->undo_requested_at)->toBeNull();
});

it('has no single-passport endpoints any more', function () {
    $passport = undoRequestPassport();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    $this->postJson("/api/data-entry/passports/{$passport->id}/agent-undo-request", ['reason' => 'x'])->assertNotFound();

    askUndo([$passport])->assertOk();
    Sanctum::actingAs(User::factory()->operationHead()->create());
    $this->postJson('/api/operation-head/agent-undo-requests/'.currentAssignment($passport)->id.'/approve')->assertNotFound();
});

it('holds the medical slip while the request waits', function () {
    $passport = undoRequestPassport();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    askUndo([$passport])->assertOk();

    $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", ['medical_slip_date' => '2026-04-20'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['medical_slip_date']);
    expect($passport->fresh()->medical_slip_date)->toBeNull();
});

it('the operations head undoing the approval clears a waiting request', function () {
    $passport = undoRequestPassport();
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    askUndo([$passport])->assertOk();

    Sanctum::actingAs(User::factory()->operationHead()->create());
    $this->postJson("/api/operation-head/passports/{$passport->id}/agent-approval/undo")->assertOk();

    $row = currentAssignment($passport);
    expect($row->status)->toBe(AgentAssignmentStatus::Pending)
        ->and($row->undo_requested_at)->toBeNull();
    $this->getJson('/api/operation-head/agent-approvals/summary')->assertJsonPath('data.undo_requests', 0);
});

it('a removed agent is no longer counted in the agent report', function () {
    $passport = undoRequestPassport();
    $agentId = currentAssignment($passport)->recruitment_agent_id;
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    askUndo([$passport])->assertOk();
    Sanctum::actingAs(User::factory()->operationHead()->create());
    approveUndo([$passport])->assertOk();

    $this->getJson("/api/agent-report/{$agentId}/passports")->assertOk()->assertJsonCount(0, 'data');
});

it('shows the passport\'s recruitment agent on All Passports', function () {
    $passport = undoRequestPassport();
    $assignment = currentAssignment($passport);
    $agent = $assignment->agent;
    Sanctum::actingAs(User::factory()->operationHead()->create());

    $row = collect($this->getJson('/api/reports/passports?view=overview&medical_status=all')->assertOk()->json('data'))
        ->firstWhere('id', $passport->id);
    expect($row['agent'])->toBe(['id' => $agent->id, 'name' => $agent->name, 'code' => $agent->code, 'pending' => false]);
});

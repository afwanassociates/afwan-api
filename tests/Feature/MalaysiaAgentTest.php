<?php

use App\Models\CashPayment;
use App\Models\MalaysiaAgent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * Malaysia agents (user, 2026-12-13): the accounts head keeps the list; the team pays them from
 * Cash Payment, like recruitment agents; Malaysia Agent Payments shows what each was paid.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01 10:00', 'Asia/Dhaka')->utc());
    $this->accounts = User::factory()->accounts()->create();
    $this->accountsHead = User::factory()->accountsHead()->create();
});

describe('Malaysia agent list', function () {
    it('lets the accounts head add, edit and deactivate agents, never delete', function () {
        Sanctum::actingAs($this->accountsHead);

        $id = $this->postJson('/api/accounts/malaysia-agents', ['name' => ' Kuala  Manpower ', 'phone' => '+60 12-345 6789'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'MA-001')
            ->assertJsonPath('data.name', 'Kuala Manpower')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');
        $this->postJson('/api/accounts/malaysia-agents', ['phone' => '123'])
            ->assertJsonValidationErrors(['name' => 'Enter the agent\'s name.']);
        $this->postJson('/api/accounts/malaysia-agents', ['name' => 'Penang Links'])
            ->assertJsonPath('data.code', 'MA-002');

        $this->patchJson("/api/accounts/malaysia-agents/{$id}", ['address' => 'Kuala Lumpur'])
            ->assertOk()->assertJsonPath('data.address', 'Kuala Lumpur');
        $this->patchJson("/api/accounts/malaysia-agents/{$id}", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson('/api/accounts/malaysia-agents?is_active=0')->assertJsonPath('data.*.id', [$id]);
        // The dropdown lists active agents only.
        $this->getJson('/api/malaysia-agents/lookup')->assertJsonPath('data.*.code', ['MA-002']);

        $this->deleteJson("/api/accounts/malaysia-agents/{$id}")->assertStatus(405);

        // The accounts team only picks an agent on a payment (user, 2026-12-13: the list is the head's).
        Sanctum::actingAs($this->accounts);
        $this->postJson('/api/accounts/malaysia-agents', ['name' => 'X'])->assertForbidden();
        $this->getJson('/api/malaysia-agents/lookup')->assertOk();

        foreach ([User::factory()->dataEntry()->create(), User::factory()->operationHead()->create(), User::factory()->admin()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/accounts/malaysia-agents', ['name' => 'X'])->assertForbidden();
            $this->getJson('/api/malaysia-agents/lookup')->assertForbidden();
        }
    });
});

describe('Malaysia agent payments', function () {
    it('pays a Malaysia agent from Cash Payment and shows the ledger', function () {
        $agent = new MalaysiaAgent(['name' => 'Kuala Manpower']);
        $agent->is_active = true;
        $agent->save();

        Sanctum::actingAs($this->accounts);
        fundAccount(50000);

        $payload = [
            'date' => '2026-10-10', 'payee_type' => 'malaysia_agent', 'malaysia_agent_id' => $agent->id,
            'payment_type' => 'malaysia_agent_payment', 'amount' => 5000, 'payment_method' => 'bank', 'company_bank_account_id' => ourBankAccountId(),
            'bank_name' => 'City Bank', 'bank_branch' => 'Motijheel', 'bank_account_name' => 'Afwan', 'bank_account_number' => '123',
            'note' => 'Part payment',
        ];
        $this->postJson('/api/accounts/cash-payments', [...$payload, 'payment_type' => 'agent_payment'])
            ->assertJsonValidationErrors(['payment_type']);
        $this->postJson('/api/accounts/cash-payments', [...$payload, 'malaysia_agent_id' => null])
            ->assertJsonValidationErrors(['malaysia_agent_id' => 'Choose the Malaysia agent.']);
        $this->postJson('/api/accounts/cash-payments', $payload)
            ->assertCreated()
            ->assertJsonPath('data.payee_type', 'malaysia_agent')
            ->assertJsonPath('data.payee_name', 'Kuala Manpower (MA-001)')
            ->assertJsonPath('data.malaysia_agent.code', 'MA-001')
            ->assertJsonPath('data.party', null);

        $this->getJson("/api/accounts/malaysia-agent-payments/{$agent->id}")
            ->assertJsonPath('data.total_paid', 0)
            ->assertJsonPath('data.pending_amount', 5000)
            ->assertJsonPath('data.pending_count', 1);

        Sanctum::actingAs($this->accountsHead);
        approveAllAccountsEntries();
        $this->postJson('/api/accounts/cash-payments', [...$payload, 'amount' => 2500])->assertCreated();
        approveAllAccountsEntries();

        $this->getJson("/api/accounts/malaysia-agent-payments/{$agent->id}")
            ->assertJsonPath('data.total_paid', 7500)
            ->assertJsonPath('data.paid_count', 2)
            ->assertJsonPath('data.payments.1.running_total', 7500);
        $this->getJson('/api/accounts/malaysia-agent-payments')->assertJsonPath('data.0.total_paid', 7500);
        Carbon::setTestNow(Carbon::parse('2026-10-20 10:00', 'Asia/Dhaka')->utc());
        $this->getJson('/api/finance/summary')
            ->assertJsonPath('data.paid_breakdown.malaysia_agent_payments', 7500)
            ->assertJsonPath('data.total_expenses', 0);
        $this->getJson("/api/accounts/cash-payments?malaysia_agent_id={$agent->id}")->assertJsonCount(2, 'data');
        expect(CashPayment::query()->whereNotNull('party_id')->count())->toBe(0);

        // An inactive agent can't be paid.
        $agent->forceFill(['is_active' => false])->save();
        Sanctum::actingAs($this->accounts);
        $this->postJson('/api/accounts/cash-payments', $payload)
            ->assertJsonValidationErrors(['malaysia_agent_id' => 'Choose an active Malaysia agent.']);

        foreach ([User::factory()->operationHead()->create(), User::factory()->dataEntry()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/accounts/malaysia-agent-payments/{$agent->id}")->assertForbidden();
        }
        // Read-only, so the admin and the super admin open it too.
        foreach ([User::factory()->admin()->create(), User::factory()->superAdmin()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/accounts/malaysia-agent-payments')->assertOk()->assertJsonPath('data.0.total_paid', 7500);
        }
    });
});

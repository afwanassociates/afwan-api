<?php

use App\Models\Party;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

function editTestCashIn(Party $party, float $amount): int
{
    return test()->postJson('/api/accounts/cash-receipts', receiptEdit($party, $amount))->assertCreated()->json('data.id');
}

function editTestCashOut(float $amount): TestResponse
{
    return test()->postJson('/api/accounts/cash-payments', [
        'date' => '2026-10-06', 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense', 'expense_category' => 'office_rent',
        'purpose' => 'Rent', 'amount' => $amount, 'payment_method' => 'cash', ...cashReceiver(),
    ]);
}

/** An approved receipt of $amount from $party; returns its id. */
function approvedReceipt(Party $party, User $clerk, float $amount): int
{
    Sanctum::actingAs($clerk);
    $id = editTestCashIn($party, $amount);
    Sanctum::actingAs(User::factory()->accountsHead()->create());
    test()->postJson("/api/accounts/approvals/cash-receipts/{$id}/approve")->assertOk();
    Sanctum::actingAs($clerk);

    return $id;
}

function receiptEdit(Party $party, float $amount): array
{
    return [
        'date' => '2026-10-05', 'party_type' => 'client', 'party_id' => $party->id,
        'business_type' => 'recruitment', 'country_code' => 'MY',
        'receipt_type' => 'cash', 'amount' => $amount, 'payment_method' => 'cash', ...cashReceiver(),
    ];
}

describe('edit requests for approved entries', function () {
    it('lets the super admin allow an edit and approve the corrected entry; the old one counts until then', function () {
        $clerk = User::factory()->accounts()->create(['name' => 'Rina']);
        $boss = User::factory()->superAdmin()->create(['name' => 'Boss']);
        $party = Party::factory()->create(['name' => 'Dhaka Sunrise']);
        $id = approvedReceipt($party, $clerk, 500000);

        // Approved: locked, but an edit may be requested.
        $this->getJson("/api/accounts/cash-receipts/{$id}")
            ->assertJsonPath('data.can.update', false)
            ->assertJsonPath('data.can.request_edit', true)
            ->assertJsonPath('data.edit_request', null);
        $this->putJson("/api/accounts/cash-receipts/{$id}/edit", receiptEdit($party, 50000))
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'The super admin has not allowed an edit of this entry.');

        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'reason' => 'Amount is 50,000'])
            ->assertOk()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.requested_by', 'Rina')
            ->assertJsonPath('data.entry.reference', 'CR-2026-0001')
            ->json('data.id');
        $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'reason' => 'Again'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reason.0', 'This entry already has an open edit or cancel request.');
        $this->getJson("/api/accounts/cash-receipts/{$id}")
            ->assertJsonPath('data.edit_request.status', 'requested')
            ->assertJsonPath('data.can.request_edit', false);

        // Only the super admin allows it.
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->postJson("/api/accounts/edit-requests/{$request}/grant")->assertForbidden();
        Sanctum::actingAs($boss);
        $this->getJson('/api/accounts/approvals/summary')
            ->assertJsonPath('data.edit_requested', 1)
            ->assertJsonPath('data.edit_todo', 1)
            ->assertJsonPath('data.is_super_admin', true);
        $this->getJson('/api/accounts/edit-requests?stage=requests')
            ->assertJsonPath('data.0.id', $request)
            ->assertJsonPath('data.0.can.grant', true)
            ->assertJsonPath('data.0.can.approve', false);
        $this->postJson("/api/accounts/edit-requests/{$request}/grant")->assertOk()->assertJsonPath('data.status', 'granted');

        // The team saves the corrected receipt: a draft, the approved one still counts.
        Sanctum::actingAs($clerk);
        $this->getJson('/api/accounts/approvals/summary')->assertJsonPath('data.edit_todo', 1);
        $this->getJson("/api/accounts/cash-receipts/{$id}")->assertJsonPath('data.can.submit_edit', true);
        $this->putJson("/api/accounts/cash-receipts/{$id}/edit", receiptEdit($party, 50000))
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.submitted_by', 'Rina');
        $this->getJson("/api/accounts/cash-receipts/{$id}")
            ->assertJsonPath('data.amount', 500000)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.edit_request.status', 'submitted');
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 500000);

        // The super admin sees what changes, sends it back once, then approves it.
        Sanctum::actingAs($boss);
        $this->getJson('/api/accounts/edit-requests?stage=approval')
            ->assertJsonPath('data.0.changes', [['field' => 'Amount', 'from' => '500,000.00', 'to' => '50,000.00']])
            ->assertJsonPath('data.0.can.approve', true);
        $this->postJson("/api/accounts/edit-requests/{$request}/return", ['reason' => 'Check the date'])
            ->assertOk()->assertJsonPath('data.status', 'granted')->assertJsonPath('data.return_reason', 'Check the date');
        Sanctum::actingAs($clerk);
        $this->putJson("/api/accounts/cash-receipts/{$id}/edit", receiptEdit($party, 50000))->assertOk();
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        Sanctum::actingAs($clerk);
        $this->getJson("/api/accounts/cash-receipts/{$id}")
            ->assertJsonPath('data.amount', 50000)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', 'Boss')
            ->assertJsonPath('data.updated_by', 'Rina')
            ->assertJsonPath('data.edit_request', null)
            ->assertJsonPath('data.can.request_edit', true);
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 50000);
        $this->getJson("/api/accounts/parties/{$party->id}/ledger")->assertJsonPath('lines.0.reference', 'CR-2026-0001');
    });

    it('refuses a draft that could never be approved, and lets the super admin decline', function () {
        $clerk = User::factory()->accounts()->create();
        $boss = User::factory()->superAdmin()->create();
        $party = Party::factory()->create();
        $id = approvedReceipt($party, $clerk, 1000);
        // 800 of the 1,000 is spent.
        Sanctum::actingAs($clerk);
        $paid = editTestCashOut(800)->assertCreated()->json('data.id');
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->postJson("/api/accounts/approvals/cash-payments/{$paid}/approve")->assertOk();

        Sanctum::actingAs($clerk);
        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'reason' => 'Was 500'])->json('data.id');
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/grant")->assertOk();

        // 500 in, 800 out: cash in hand would go below zero.
        Sanctum::actingAs($clerk);
        $this->putJson("/api/accounts/cash-receipts/{$id}/edit", receiptEdit($party, 500))->assertUnprocessable();
        $this->getJson("/api/accounts/cash-receipts/{$id}")->assertJsonPath('data.amount', 1000)->assertJsonPath('data.edit_request.status', 'granted');

        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/decline", ['reason' => ''])->assertUnprocessable();
        $this->postJson("/api/accounts/edit-requests/{$request}/decline", ['reason' => 'Not needed'])
            ->assertOk()->assertJsonPath('data.status', 'declined');
        Sanctum::actingAs($clerk);
        $this->getJson("/api/accounts/cash-receipts/{$id}")->assertJsonPath('data.edit_request', null)->assertJsonPath('data.amount', 1000);
    });

    it('only takes requests for approved entries, from the accounts team', function () {
        $clerk = User::factory()->accounts()->create();
        $party = Party::factory()->create();
        Sanctum::actingAs($clerk);
        $pending = editTestCashIn($party, 1000);

        $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $pending, 'reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reason.0', 'Only an approved entry needs an edit request. Edit this one directly.');
        $this->getJson("/api/accounts/cash-receipts/{$pending}")->assertJsonPath('data.can.request_edit', false);

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $pending, 'reason' => 'x'])->assertForbidden();
    });

    it('corrects an approved payment the same way', function () {
        $clerk = User::factory()->accounts()->create();
        $boss = User::factory()->superAdmin()->create();
        $party = Party::factory()->create();
        approvedReceipt($party, $clerk, 5000);
        $paid = editTestCashOut(800)->assertCreated()->json('data.id');
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->postJson("/api/accounts/approvals/cash-payments/{$paid}/approve")->assertOk();

        Sanctum::actingAs($clerk);
        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-payments', 'id' => $paid, 'reason' => 'Rent was 900'])->json('data.id');
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/grant")->assertOk();
        Sanctum::actingAs($clerk);
        $this->putJson("/api/accounts/cash-payments/{$paid}/edit", [
            'date' => '2026-10-06', 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense', 'expense_category' => 'office_rent',
            'purpose' => 'Rent', 'amount' => 900, 'payment_method' => 'cash', ...cashReceiver(),
        ])->assertOk();
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")->assertOk();
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 4100);
    });
});

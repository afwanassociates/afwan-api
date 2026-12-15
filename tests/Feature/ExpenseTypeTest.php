<?php

use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * Expense types (user, 2026-12-14): the accounts head adds, renames and deactivates them; expense
 * payments and owner loan bills pick an active one. Never deleted.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 10:00', 'Asia/Dhaka')->utc());
    $this->accounts = User::factory()->accounts()->create();
    $this->head = User::factory()->accountsHead()->create();
});

it('lets the accounts head keep the expense types; the team only picks an active one', function () {
    Sanctum::actingAs($this->head);
    $this->getJson('/api/accounts/expense-types')->assertOk()->assertJsonCount(11, 'data')
        ->assertJsonPath('data.0.key', 'office_rent')->assertJsonPath('data.10.key', 'other');

    $id = $this->postJson('/api/accounts/expense-types', ['label' => ' Bank charges '])->assertCreated()
        ->assertJsonPath('data.key', 'bank_charges')->assertJsonPath('data.label', 'Bank charges')
        ->assertJsonPath('data.is_active', true)->json('data.id');
    $this->postJson('/api/accounts/expense-types', ['label' => 'Bank charges'])
        ->assertJsonValidationErrors(['label' => 'This expense type already exists.']);
    $this->postJson('/api/accounts/expense-types', [])->assertJsonValidationErrors(['label' => 'Enter the expense type name.']);
    $this->getJson('/api/accounts/expense-types')->assertJsonPath('data.11.key', 'bank_charges');
    $this->deleteJson("/api/accounts/expense-types/{$id}")->assertStatus(405);

    // The accounts team pays with it; renaming keeps the key and renames it on the entry.
    Sanctum::actingAs($this->accounts);
    $this->getJson('/api/accounts/expense-types-lookup')->assertOk()->assertJsonPath('data.11', ['value' => 'bank_charges', 'label' => 'Bank charges']);
    $this->getJson('/api/accounts/expense-types')->assertForbidden();
    $this->postJson('/api/accounts/expense-types', ['label' => 'X'])->assertForbidden();
    fundAccount(5000, 'cash');
    $payment = [
        'date' => '2026-10-10', 'payee_type' => 'other', 'payee_name' => 'City Bank', 'payment_type' => 'expense',
        'expense_category' => 'bank_charges', 'purpose' => 'Charges', 'amount' => 100, 'payment_method' => 'cash', ...cashReceiver(),
    ];
    $paymentId = $this->postJson('/api/accounts/cash-payments', $payment)->assertCreated()->json('data.id');

    Sanctum::actingAs($this->head);
    $this->patchJson("/api/accounts/expense-types/{$id}", ['label' => 'Bank fees'])->assertOk()
        ->assertJsonPath('data.key', 'bank_charges')->assertJsonPath('data.label', 'Bank fees');
    $this->getJson('/api/accounts/expense-types')->assertJsonPath('data.11.entries_count', 1);
    $this->patchJson("/api/accounts/expense-types/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

    // Inactive: not offered for new payments; the old one keeps it and can still be edited.
    Sanctum::actingAs($this->accounts);
    $this->getJson('/api/accounts/expense-types-lookup')->assertJsonCount(11, 'data');
    $this->postJson('/api/accounts/cash-payments', $payment)
        ->assertJsonValidationErrors(['expense_category' => 'Choose an active expense type.']);
    $this->putJson("/api/accounts/cash-payments/{$paymentId}", [...$payment, 'amount' => 120])->assertOk()
        ->assertJsonPath('data.expense_category', 'bank_charges');

    Sanctum::actingAs(User::factory()->dataEntry()->create());
    $this->getJson('/api/accounts/expense-types-lookup')->assertForbidden();
});

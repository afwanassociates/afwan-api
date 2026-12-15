<?php

use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\MalaysiaAgent;
use App\Models\Party;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/**
 * Our bank accounts (user, 2026-12-14): the accounts head keeps the list; a bank payment names the
 * account the money left from and the receiver's bank, a bank receipt the account it came into
 * and the sender's bank. The other side's bank fills in from last time.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 10:00', 'Asia/Dhaka')->utc());
    $this->accounts = User::factory()->accounts()->create();
    $this->head = User::factory()->accountsHead()->create();
});

it('lets the accounts head keep our bank accounts, never delete; the team only picks one', function () {
    Sanctum::actingAs($this->head);

    $id = $this->postJson('/api/accounts/bank-accounts', [
        'bank_name' => ' Dutch-Bangla  Bank ', 'branch' => 'Motijheel', 'account_name' => 'Afwan Associates', 'account_number' => '110 220 330',
    ])->assertCreated()
        ->assertJsonPath('data.bank_name', 'Dutch-Bangla Bank')
        ->assertJsonPath('data.account_number', '110220330')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.label', 'Dutch-Bangla Bank, Motijheel · 110220330 (Afwan Associates)')
        ->json('data.id');
    $this->postJson('/api/accounts/bank-accounts', ['bank_name' => 'X', 'branch' => 'Y', 'account_name' => 'Z', 'account_number' => '110220330'])
        ->assertJsonValidationErrors(['account_number' => 'This account number is already in the list.']);
    $this->postJson('/api/accounts/bank-accounts', [])
        ->assertJsonValidationErrors(['bank_name', 'branch', 'account_name', 'account_number']);
    $other = $this->postJson('/api/accounts/bank-accounts', ['bank_name' => 'Sonali Bank', 'branch' => 'Feni', 'account_name' => 'Afwan', 'account_number' => '999'])
        ->assertCreated()->json('data.id');

    $this->patchJson("/api/accounts/bank-accounts/{$id}", ['branch' => 'Gulshan', 'account_number' => '110220330'])
        ->assertOk()->assertJsonPath('data.branch', 'Gulshan');
    // A person's own account that holds company money (user, 2026-12-15).
    $this->postJson('/api/accounts/bank-accounts', [
        'bank_name' => 'City Bank', 'branch' => 'Feni', 'account_name' => 'Md Karim', 'account_number' => '7771', 'held_by' => ' Md.  Karim ',
    ])->assertCreated()->assertJsonPath('data.held_by', 'Md. Karim')
        ->assertJsonPath('data.label', 'City Bank, Feni · 7771 (Md Karim) · held by Md. Karim');
    $this->getJson('/api/accounts/bank-accounts')->assertJsonPath('data.2.held_by', null);
    $this->patchJson("/api/accounts/bank-accounts/{$other}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    $this->getJson('/api/accounts/bank-accounts')->assertOk()->assertJsonCount(3, 'data');
    $this->deleteJson("/api/accounts/bank-accounts/{$id}")->assertStatus(405);

    // The accounts team sees only the active ones to pick; it does not keep the list.
    Sanctum::actingAs($this->accounts);
    $this->getJson('/api/accounts/bank-accounts/lookup')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/accounts/bank-accounts')->assertForbidden();
    $this->postJson('/api/accounts/bank-accounts', ['bank_name' => 'X'])->assertForbidden();

    Sanctum::actingAs(User::factory()->dataEntry()->create());
    $this->getJson('/api/accounts/bank-accounts/lookup')->assertForbidden();
});

it('records our account on bank payments and receipts and fills the other side from last time', function () {
    Sanctum::actingAs($this->accounts);
    $ours = ourBankAccountId();
    $party = Party::factory()->create();
    $bank = fn (array $other) => ['payment_method' => 'bank', 'company_bank_account_id' => $ours, ...$other];

    // A receipt: into our account, from the party's bank.
    $this->postJson('/api/accounts/cash-receipts', [
        'date' => '2026-10-01', 'party_type' => 'client', 'party_id' => $party->id,
        'business_type' => 'recruitment', 'country_code' => 'MY', 'receipt_type' => 'cash', 'amount' => 9000,
        ...$bank(['bank_name' => 'City Bank', 'bank_branch' => 'Feni', 'bank_account_name' => 'Karim', 'bank_account_number' => '5551']),
    ])->assertCreated()
        ->assertJsonPath('data.company_bank_account.id', $ours)
        ->assertJsonPath('data.bank_name', 'City Bank');
    approveAllAccountsEntries();
    $this->getJson("/api/accounts/last-bank?for=receipt&party_id={$party->id}")
        ->assertOk()->assertJsonPath('data.bank_account_number', '5551');

    // A bank payment needs our account.
    $agent = MalaysiaAgent::create(['name' => 'Kuala Manpower']);
    $payment = [
        'date' => '2026-10-02', 'payee_type' => 'malaysia_agent', 'malaysia_agent_id' => $agent->id,
        'payment_type' => 'malaysia_agent_payment', 'amount' => 1000,
        'payment_method' => 'bank', 'bank_name' => 'Maybank', 'bank_branch' => 'KL', 'bank_account_name' => 'Kuala Manpower', 'bank_account_number' => '7771',
    ];
    $this->postJson('/api/accounts/cash-payments', $payment)
        ->assertJsonValidationErrors(['company_bank_account_id' => 'Choose our bank account the money was paid from.']);
    $id = $this->postJson('/api/accounts/cash-payments', [...$payment, 'company_bank_account_id' => $ours])
        ->assertCreated()
        ->assertJsonPath('data.company_bank_account.label', 'Dutch-Bangla Bank, Motijheel · 1001001001 (Afwan Associates)')
        ->json('data.id');
    expect(CashPayment::find($id)->company_bank_account_id)->toBe($ours);

    // The receiver's bank from last time, per payee.
    $this->getJson("/api/accounts/last-bank?for=payment&payee_type=malaysia_agent&malaysia_agent_id={$agent->id}")
        ->assertJsonPath('data', ['bank_name' => 'Maybank', 'bank_branch' => 'KL', 'bank_account_name' => 'Kuala Manpower', 'bank_account_number' => '7771']);
    $this->getJson('/api/accounts/last-bank?for=payment&payee_type=malaysia_agent&malaysia_agent_id=999')->assertJsonPath('data', null);
    $this->getJson("/api/accounts/last-bank?for=payment&payee_type=client&party_id={$party->id}")->assertJsonPath('data', null);

    // A cash entry keeps no bank account.
    $cash = $this->postJson('/api/accounts/cash-receipts', [
        'date' => '2026-10-03', 'party_type' => 'client', 'party_id' => $party->id,
        'business_type' => 'recruitment', 'country_code' => 'MY', 'receipt_type' => 'cash', 'amount' => 100,
        'payment_method' => 'cash', ...cashReceiver(), 'company_bank_account_id' => $ours,
    ])->assertCreated()->json('data.id');
    expect(CashReceipt::find($cash)->company_bank_account_id)->toBeNull();

    // An inactive account can't be picked.
    Sanctum::actingAs($this->head);
    $this->patchJson("/api/accounts/bank-accounts/{$ours}", ['is_active' => false])->assertOk();
    Sanctum::actingAs($this->accounts);
    $this->postJson('/api/accounts/cash-payments', [...$payment, 'company_bank_account_id' => $ours])
        ->assertJsonValidationErrors(['company_bank_account_id' => 'Choose an active bank account of ours.']);
});

it("shows one account's ledger: approved money in and out with the running balance", function () {
    Sanctum::actingAs($this->accounts);
    $ours = ourBankAccountId();
    $party = Party::factory()->create(['name' => 'Karim Traders']);
    $receipt = fn (float $amount, string $date, array $extra = []) => $this->postJson('/api/accounts/cash-receipts', [
        'date' => $date, 'party_type' => 'client', 'party_id' => $party->id,
        'business_type' => 'recruitment', 'country_code' => 'MY', 'receipt_type' => 'cash', 'amount' => $amount,
        'payment_method' => 'bank', 'company_bank_account_id' => $ours,
        'bank_name' => 'City Bank', 'bank_branch' => 'Feni', 'bank_account_name' => 'Karim', 'bank_account_number' => '5551', ...$extra,
    ])->assertCreated();
    $receipt(10000, '2026-10-01');
    $receipt(5000, '2026-10-03');
    approveAllAccountsEntries();
    $this->postJson('/api/accounts/cash-payments', [
        'date' => '2026-10-02', 'payee_type' => 'other', 'payee_name' => 'Rahman Properties', 'payment_type' => 'expense',
        'expense_category' => 'office_rent', 'purpose' => 'Rent', 'amount' => 3000,
        'payment_method' => 'bank', 'company_bank_account_id' => $ours,
        'bank_name' => 'DBBL', 'bank_branch' => 'Uttara', 'bank_account_name' => 'Rahman', 'bank_account_number' => '777',
    ])->assertCreated();
    approveAllAccountsEntries();
    // Still waiting for approval: not counted.
    $receipt(99999, '2026-10-04');

    Sanctum::actingAs($this->head);
    $this->getJson("/api/accounts/bank-accounts/{$ours}/ledger")->assertOk()
        ->assertJsonPath('data.account.id', $ours)
        ->assertJsonPath('data.money_in', 15000)
        ->assertJsonPath('data.money_out', 3000)
        ->assertJsonPath('data.balance', 12000)
        ->assertJsonPath('data.rows.1.purpose', 'Rent')
        ->assertJsonCount(3, 'data.rows')
        ->assertJsonPath('data.rows.0.kind', 'receipt')
        ->assertJsonPath('data.rows.0.name', "Karim Traders ({$party->code})")
        ->assertJsonPath('data.rows.0.balance', 10000)
        ->assertJsonPath('data.rows.1.kind', 'payment')
        ->assertJsonPath('data.rows.1.name', 'Rahman Properties')
        ->assertJsonPath('data.rows.1.other_bank', 'DBBL, Uttara · Rahman 777')
        ->assertJsonPath('data.rows.1.balance', 7000)
        ->assertJsonPath('data.rows.2.balance', 12000);

    // The outside banks we dealt with: the party's bank (money in) and the payee's (money out).
    $this->getJson('/api/accounts/bank-accounts/outside')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.account_number', '5551')
        ->assertJsonPath('data.0.bank_name', 'City Bank')
        ->assertJsonPath('data.0.money_in', 15000)
        ->assertJsonPath('data.0.entries', 2)
        ->assertJsonPath('data.1.account_number', '777')
        ->assertJsonPath('data.1.money_out', 3000)
        ->assertJsonPath('data.1.names', ['Rahman Properties']);
    $this->getJson('/api/accounts/bank-accounts/outside/5551/ledger')->assertOk()
        ->assertJsonPath('data.account.account_name', 'Karim')
        ->assertJsonPath('data.money_in', 15000)
        ->assertJsonPath('data.balance', 15000)
        ->assertJsonCount(2, 'data.rows')
        ->assertJsonPath('data.rows.0.our_account', 'Dutch-Bangla Bank, Motijheel · 1001001001 (Afwan Associates)');
    $this->getJson('/api/accounts/bank-accounts/outside/0000/ledger')->assertNotFound();

    Sanctum::actingAs($this->accounts);
    $this->getJson("/api/accounts/bank-accounts/{$ours}/ledger")->assertForbidden();
    $this->getJson('/api/accounts/bank-accounts/outside')->assertForbidden();
});

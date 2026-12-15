<?php

use App\Models\CashReceipt;
use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/** An approved cash receipt of $amount from $party (prepared by $clerk); returns its id. */
function cancelTestReceipt(Party $party, User $clerk, float $amount, array $extra = []): int
{
    Sanctum::actingAs($clerk);
    $id = test()->postJson('/api/accounts/cash-receipts', [
        'date' => '2026-10-05', 'party_type' => 'client', 'party_id' => $party->id,
        'business_type' => 'recruitment', 'country_code' => 'MY',
        'receipt_type' => 'cash', 'amount' => $amount, 'payment_method' => 'cash', ...cashReceiver(), ...$extra,
    ])->assertCreated()->json('data.id');
    Sanctum::actingAs(User::factory()->accountsHead()->create());
    test()->postJson("/api/accounts/approvals/cash-receipts/{$id}/approve")->assertOk();
    Sanctum::actingAs($clerk);

    return $id;
}

describe('cancelling approved entries', function () {
    it('cancels an approved receipt with the super admin\'s approval: out of the books, kept on record', function () {
        $clerk = User::factory()->accounts()->create(['name' => 'Rina']);
        $boss = User::factory()->superAdmin()->create(['name' => 'Boss']);
        $party = Party::factory()->create();
        $id = cancelTestReceipt($party, $clerk, 20000);

        $this->getJson("/api/accounts/cash-receipts/{$id}")->assertJsonPath('data.can.request_cancel', true);
        $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'kind' => 'cancel', 'reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Say why this entry must be cancelled.']);
        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'kind' => 'cancel', 'reason' => 'Entered by mistake'])
            ->assertOk()
            ->assertJsonPath('data.kind', 'cancel')
            ->assertJsonPath('data.status_label', 'Cancel requested')
            ->json('data.id');
        // One open request at a time; still counting while it waits.
        $this->getJson("/api/accounts/cash-receipts/{$id}")
            ->assertJsonPath('data.edit_request.kind', 'cancel')
            ->assertJsonPath('data.can.request_edit', false)
            ->assertJsonPath('data.can.request_cancel', false)
            ->assertJsonPath('data.can.submit_edit', false);
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 20000);

        // Only the super admin decides; there is no draft to allow.
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")->assertForbidden();
        Sanctum::actingAs($boss);
        $this->getJson('/api/accounts/approvals/summary')->assertJsonPath('data.edit_todo', 1);
        $this->getJson('/api/accounts/edit-requests?stage=requests')
            ->assertJsonPath('data.0.kind', 'cancel')
            ->assertJsonPath('data.0.can', ['grant' => false, 'decline' => true, 'approve' => true, 'send_back' => false, 'edit' => false]);
        $this->postJson("/api/accounts/edit-requests/{$request}/grant")->assertUnprocessable();
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.status_label', 'Cancel approved');

        // Out of the books, the ledger and the list; kept, and listed when asked for.
        Sanctum::actingAs($clerk);
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 0);
        $this->getJson("/api/accounts/parties/{$party->id}/ledger")->assertJsonPath('lines', [])->assertJsonPath('pending', []);
        $this->getJson('/api/accounts/cash-book?from=2026-10-05&to=2026-10-05')->assertOk()->assertDontSee('CR-2026-0001');
        $this->getJson('/api/accounts/cash-receipts')->assertJsonCount(0, 'data')->assertJsonPath('meta.totals.amount', 0);
        $this->getJson('/api/accounts/cash-receipts?status=cancelled')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'cancelled')
            ->assertJsonPath('data.0.status_label', 'Cancelled')
            ->assertJsonPath('data.0.cancelled_by', 'Boss')
            ->assertJsonPath('data.0.cancel_reason', 'Entered by mistake')
            ->assertJsonPath('data.0.can', ['request_edit' => false, 'request_cancel' => false, 'submit_edit' => false, 'update' => false, 'delete' => false, 'approve' => false, 'send_back' => false]);
        expect(CashReceipt::query()->find($id))->not->toBeNull();

        // The Approvals page lists it for the super admin, the accounts head and admins.
        foreach ([$boss, User::factory()->accountsHead()->create(), User::factory()->admin()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/accounts/approvals?status=cancelled')
                ->assertOk()
                ->assertJsonPath('data.0.reference', 'CR-2026-0001')
                ->assertJsonPath('data.0.cancelled_by', 'Boss')
                ->assertJsonPath('data.0.cancel_reason', 'Entered by mistake');
        }
        Sanctum::actingAs($clerk);
        $this->getJson('/api/accounts/approvals?status=cancelled')->assertForbidden();

        // Its history: who asked, who cancelled, and the entry as it was.
        $this->getJson("/api/accounts/history/cash-receipts/{$id}")
            ->assertOk()
            ->assertJsonPath('data.entry.status', 'cancelled')
            ->assertJsonPath('data.entry.cancelled_by', 'Boss')
            ->assertJsonPath('data.requests.0.kind', 'cancel')
            ->assertJsonPath('data.requests.0.requested_by', 'Rina')
            ->assertJsonPath('data.requests.0.decided_by', 'Boss')
            ->assertJsonFragment(['field' => 'Amount', 'value' => '20,000.00'])
            ->assertJsonFragment(['field' => 'Date', 'value' => '05-10-2026']);
    });

    it('makes the passports a cancelled receipt paid due again, keeping what it paid for', function () {
        $party = Party::factory()->agency()->create();
        $company = Company::factory()->create(['name' => 'Top Glove', 'country_code' => 'MY']);
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->putJson("/api/payment-report/rates/companies/{$company->id}", ['rate' => 45000])->assertOk();
        $passport = PassportEntry::factory()->create(['reference_id' => $party->id, 'company_id' => $company->id, 'country_code' => 'BD']);
        $clerk = User::factory()->accounts()->create();
        Sanctum::actingAs($clerk);
        $id = $this->postJson('/api/accounts/cash-receipts', paymentReportReceipt($party, $company, 45000, [$passport]))->assertCreated()->json('data.id');
        approveAllAccountsEntries();

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/payment-report')->assertJsonPath('summary.due', 0);

        Sanctum::actingAs($clerk);
        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'kind' => 'cancel', 'reason' => 'Wrong party'])->json('data.id');
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")->assertOk();

        $this->getJson('/api/payment-report')->assertJsonPath('summary.due', 45000);
        expect(DB::table('cash_receipt_passports')->count())->toBe(0);
        Sanctum::actingAs($clerk);
        $this->getJson("/api/accounts/cash-receipts/{$id}")
            ->assertJsonPath('data.companies.0.company_name', 'Top Glove')
            ->assertJsonPath('data.companies.0.passports.0.id', $passport->id)
            ->assertJsonPath('data.passport_count', 1);
    });

    it('refuses to cancel a receipt whose cash was spent, and lets the super admin decline', function () {
        $clerk = User::factory()->accounts()->create();
        $boss = User::factory()->superAdmin()->create();
        $id = cancelTestReceipt(Party::factory()->create(), $clerk, 1000);
        $paid = $this->postJson('/api/accounts/cash-payments', [
            'date' => '2026-10-06', 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense', 'expense_category' => 'office_rent',
            'purpose' => 'Rent', 'amount' => 800, 'payment_method' => 'cash', ...cashReceiver(),
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->postJson("/api/accounts/approvals/cash-payments/{$paid}/approve")->assertOk();

        Sanctum::actingAs($clerk);
        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'kind' => 'cancel', 'reason' => 'Mistake'])->json('data.id');
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
        expect(CashReceipt::query()->find($id)->status->value)->toBe('approved');

        $this->postJson("/api/accounts/edit-requests/{$request}/decline", ['reason' => 'Cancel the rent first'])
            ->assertOk()
            ->assertJsonPath('data.status_label', 'Cancel declined');
        Sanctum::actingAs($clerk);
        $this->getJson("/api/accounts/cash-receipts/{$id}")->assertJsonPath('data.can.request_cancel', true);
    });

    it('cancels payments and transfers the same way, and only approved ones', function () {
        $clerk = User::factory()->accounts()->create();
        Sanctum::actingAs($clerk);
        fundAccount(5000, 'cash');
        $payment = $this->postJson('/api/accounts/cash-payments', [
            'date' => '2026-10-06', 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense', 'expense_category' => 'office_rent',
            'purpose' => 'Rent', 'amount' => 800, 'payment_method' => 'cash', ...cashReceiver(),
        ])->assertCreated()->json('data.id');

        // Pending: deleted directly, not cancelled.
        $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-payments', 'id' => $payment, 'kind' => 'cancel', 'reason' => 'Mistake'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reason.0', 'Only an approved entry is cancelled this way. Delete this one directly.');

        approveAllAccountsEntries();
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 4200);
        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-payments', 'id' => $payment, 'kind' => 'cancel', 'reason' => 'Paid twice'])->json('data.id');
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")->assertOk();

        Sanctum::actingAs($clerk);
        financeSummary('/api/accounts/cash-settings')->assertJsonPath('data.cash_in_hand', 5000);
        $this->getJson('/api/accounts/cash-payments')->assertJsonCount(0, 'data');
        $this->getJson('/api/accounts/cash-payments?status=cancelled')->assertJsonPath('data.0.cancel_reason', 'Paid twice');
    });

    it('keeps what an approved edit changed in the entry\'s history', function () {
        $clerk = User::factory()->accounts()->create(['name' => 'Rina']);
        $boss = User::factory()->superAdmin()->create(['name' => 'Boss']);
        $party = Party::factory()->create();
        $id = cancelTestReceipt($party, $clerk, 5000);

        $request = $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $id, 'reason' => 'Was 4,000'])->json('data.id');
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/grant")->assertOk();
        Sanctum::actingAs($clerk);
        $this->putJson("/api/accounts/cash-receipts/{$id}/edit", [
            'date' => '2026-10-05', 'party_type' => 'client', 'party_id' => $party->id,
            'business_type' => 'recruitment', 'country_code' => 'MY',
            'receipt_type' => 'cash', 'amount' => 4000, 'payment_method' => 'cash', ...cashReceiver(),
        ])->assertOk();
        Sanctum::actingAs($boss);
        $this->postJson("/api/accounts/edit-requests/{$request}/approve")->assertOk();

        $this->getJson("/api/accounts/history/cash-receipts/{$id}")
            ->assertOk()
            ->assertJsonPath('data.entry.amount', 4000)
            ->assertJsonPath('data.requests.0.kind', 'edit')
            ->assertJsonPath('data.requests.0.status_label', 'Edit approved')
            ->assertJsonPath('data.requests.0.reason', 'Was 4,000')
            ->assertJsonPath('data.requests.0.submitted_by', 'Rina')
            ->assertJsonPath('data.requests.0.decided_by', 'Boss')
            ->assertJsonPath('data.requests.0.changes.0.field', 'Amount')
            ->assertJsonPath('data.requests.0.changes.0.from', '5,000.00')
            ->assertJsonPath('data.requests.0.changes.0.to', '4,000.00')
            ->assertJsonCount(1, 'data.requests.0.changes');
    });
});

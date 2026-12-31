<?php

use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\PassportLedger;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Step payments (user, 2026-12-10, the agent sheet): a reference owes for each step done
 * (Fit, Calling, Visa: its own amounts per company), the whole price once flown; nothing more
 * than what is due now is received.
 */
describe('step payments', function () {
    beforeEach(function () {
        $this->staff = User::factory()->accounts()->create();
        $this->head = User::factory()->accountsHead()->create();
        $this->party = Party::factory()->agency()->create(['name' => 'Bangla Tour and Travels']);
        $this->company = Company::factory()->create(['name' => 'LNN Trade Wind', 'country_code' => 'MY', 'rate' => null]);

        // Price 8,00,000 (the party rate); step payments apart: Fit 1,00,000, Calling 1,50,000,
        // Visa 3,00,000, Flight the rest (2,50,000).
        Sanctum::actingAs($this->head);
        $this->putJson('/api/payment-report/rates/references', [
            'party_id' => $this->party->id, 'company_id' => $this->company->id, 'rate' => 800000,
        ])->assertOk();
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id,
            'steps' => ['medical' => 100000, 'calling' => 150000, 'visa' => 300000],
        ])->assertOk();
        Sanctum::actingAs($this->staff);

        $make = function (string $stage, string $status) {
            $passport = PassportEntry::factory()->create([
                'reference_id' => $this->party->id, 'company_id' => $this->company->id, 'country_code' => 'BD',
            ]);
            DB::table('passport_entries')->where('id', $passport->id)->update(['current_stage' => $stage, 'stage_status' => $status]);

            return $passport->fresh();
        };
        $this->fit = $make('calling', 'waiting');      // fit done: owes 1,00,000
        $this->calling = $make('visa', 'in_process');  // calling done: 2,50,000
        $this->flown = $make('completed', 'waiting');  // flown: 8,00,000
        $this->medical = $make('medical', 'pending');  // not fit yet: nothing
        $this->fitOnly = $make('medical', 'fit');      // fit: 1,00,000

        $this->receipt = fn (array $ids, float $amount, bool $full = false) => $this->postJson('/api/accounts/cash-receipts', [
            'date' => '2026-12-10', 'party_type' => 'client', 'party_id' => $this->party->id, 'receipt_type' => 'cash',
            'business_type' => 'recruitment', 'country_code' => 'MY', 'amount' => $amount, 'payment_method' => 'cash',
            'companies' => [['company_id' => $this->company->id, 'amount' => $amount, 'is_full_payment' => $full, 'passport_ids' => $ids]],
        ]);
    });

    it('shows what each passport owes now on the cash receive list', function () {
        $passports = collect($this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertOk()->json('data.0.passports'))->keyBy('id');

        expect($passports[$this->fit->id])->toMatchArray(['price' => 800000.0, 'due' => 100000.0, 'due_total' => 800000.0, 'step' => 'Fit', 'can_tick' => true])
            ->and($passports[$this->calling->id])->toMatchArray(['due' => 250000.0, 'can_tick' => true])
            ->and($passports[$this->flown->id])->toMatchArray(['due' => 800000.0])
            ->and($passports[$this->medical->id])->toMatchArray(['due' => 0.0, 'step' => 'Before fit', 'can_tick' => false]);
    });

    it('takes more than is due now: it pays the other passports, then stays as an advance', function () {
        // Owed now: 1,00,000 + 2,50,000 + 8,00,000 + 1,00,000 = 12,50,000.
        ($this->receipt)([$this->fit->id], 150000)->assertCreated();
        $dues = fn () => collect($this->getJson("/api/accounts/parties/{$this->party->id}/passports")->json('data.0.passports'))->keyBy('id');
        // Fit first, the oldest entry first: 50,000 left pays the next one's Fit.
        expect((float) $dues()[$this->fit->id]['due'])->toBe(0.0)
            ->and((float) $dues()[$this->calling->id]['due'])->toBe(200000.0);
        ($this->receipt)([$this->flown->id, $this->medical->id], 1150000)->assertCreated();
        expect($dues()->sum('due'))->toEqual(0);
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports")->assertOk();
    });

    it('lists the payment report with due now beside the whole due', function () {
        ($this->receipt)([$this->fit->id], 40000)->assertCreated();
        Sanctum::actingAs($this->head);

        $report = $this->getJson('/api/payment-report?reference_id='.$this->party->id)->assertOk();
        $rows = collect($report->json('data.0.companies.0.passports'))->keyBy('id');
        expect($rows[$this->fit->id])->toMatchArray(['owed_now' => 100000.0, 'due_now' => 60000.0, 'due' => 760000.0, 'step_label' => 'Fit'])
            ->and($rows[$this->medical->id])->toMatchArray(['owed_now' => 0.0, 'due_now' => 0.0]);
        // 60,000 + 2,50,000 + 8,00,000 + 1,00,000.
        expect($report->json('data.0.companies.0.due_now'))->toEqual(1210000)
            ->and($report->json('summary.due_now'))->toEqual(1210000);
    });

    it('adds up the passports per step like the agent sheet, paid filling Fit first', function () {
        ($this->receipt)([$this->fit->id, $this->fitOnly->id], 200000)->assertCreated();
        ($this->receipt)([$this->calling->id], 150000)->assertCreated();
        Sanctum::actingAs($this->head);

        $response = $this->getJson('/api/payment-report/steps?country_code=MY')->assertOk();
        expect($response->json('steps.*.label'))->toBe(['MYGRAM slip', 'Fit', 'Calling', 'Visa', 'Flight']);
        $row = $response->json('data.0');
        expect($row['reference']['name'])->toBe('Bangla Tour and Travels')
            ->and($row['has_steps'])->toBeTrue()
            ->and($row['steps']['medical'])->toMatchArray(['qty' => 4, 'rate' => 100000.0, 'total' => 400000.0, 'paid' => 350000.0, 'due' => 50000.0])
            ->and($row['steps']['calling'])->toMatchArray(['qty' => 2, 'rate' => 150000.0, 'total' => 300000.0, 'paid' => 0.0, 'due' => 300000.0])
            ->and($row['steps']['visa'])->toMatchArray(['qty' => 1, 'total' => 300000.0])
            ->and($row['steps']['flight'])->toMatchArray(['qty' => 1, 'rate' => 250000.0, 'total' => 250000.0])
            // Total due: only passports at Fit, Calling or Visa done (the flown one's 8,00,000 is
            // in the Flight column only).
            ->and($row)->toMatchArray(['total' => 1250000.0, 'paid' => 350000.0, 'waiting' => 350000.0, 'due' => 200000.0, 'ahead' => 0.0]);
        // Fit first: 1,00,000 each for fit, calling and flown, then 50,000 of fitOnly's. Still due:
        // calling's 1,50,000 and fitOnly's 50,000.
        expect($response->json('totals.due'))->toEqual(200000);
    });

    it('lists the passports behind a step count, each with its reference and company', function () {
        Sanctum::actingAs($this->head);
        $other = Company::factory()->create(['country_code' => 'MY']);
        PassportEntry::factory()->create(['reference_id' => $this->party->id, 'company_id' => $other->id]);
        $list = fn (string $step) => $this->getJson('/api/payment-report/steps/passports?'.http_build_query([
            'reference_id' => $this->party->id, 'company_id' => $this->company->id, 'step' => $step,
        ]))->assertOk()->json('data');

        // As counted on the report: Fit 4, Calling 2, Visa 1, Flight 1; entry number order.
        expect(array_column($list('medical'), 'id'))->toBe([$this->fit->id, $this->calling->id, $this->flown->id, $this->fitOnly->id])
            ->and(array_column($list('calling'), 'id'))->toBe([$this->calling->id, $this->flown->id])
            ->and(array_column($list('visa'), 'id'))->toBe([$this->flown->id])
            ->and(array_column($list('flight'), 'id'))->toBe([$this->flown->id]);
        expect($list('flight')[0])->toMatchArray([
            'entry_no' => $this->flown->entry_no,
            'passport_name' => $this->flown->passport_name,
            'passport_number' => $this->flown->passport_number,
            'reference' => ['id' => $this->party->id, 'code' => $this->party->code, 'name' => 'Bangla Tour and Travels'],
            'company' => ['id' => $this->company->id, 'name' => 'LNN Trade Wind'],
        ]);

        // A step that is not on the report, and a user without the report.
        $this->getJson('/api/payment-report/steps/passports?'.http_build_query([
            'reference_id' => $this->party->id, 'company_id' => $this->company->id, 'step' => 'bmet',
        ]))->assertUnprocessable();
        Sanctum::actingAs(User::factory()->create(['role' => 'data_entry']));
        $this->getJson('/api/payment-report/steps/passports?'.http_build_query([
            'reference_id' => $this->party->id, 'company_id' => $this->company->id, 'step' => 'medical',
        ]))->assertForbidden();
    });

    it('shows the party balance: what may be refunded, a refund allowed over it', function () {
        // Charged now: 1,00,000 + 2,50,000 + 8,00,000 + 1,00,000 = 12,50,000; received 12,80,000.
        $this->postJson('/api/accounts/cash-receipts', [
            'date' => '2026-12-10', 'party_type' => 'client', 'party_id' => $this->party->id, 'receipt_type' => 'cash',
            'business_type' => 'recruitment', 'country_code' => 'MY', 'amount' => 1280000, 'payment_method' => 'cash',
        ])->assertCreated();
        approveAllAccountsEntries();
        $refund = fn (float $amount) => $this->postJson('/api/accounts/cash-payments', [
            'date' => '2026-12-10', 'payee_type' => 'client', 'party_id' => $this->party->id, 'payment_type' => 'refund',
            'amount' => $amount, 'payment_method' => 'cash', ...cashReceiver(),
        ]);
        $balance = fn () => $this->getJson("/api/accounts/parties/{$this->party->id}/balance")->assertOk()->json('data');
        expect($balance())->toMatchArray(['received' => 1280000, 'refunded' => 0, 'charged' => 1250000, 'balance' => 30000, 'refundable' => 30000]);

        // A refund waiting for approval counts at once; editing it leaves itself out.
        $id = $refund(30000)->assertCreated()->json('data.id');
        expect($balance())->toMatchArray(['refunded' => 30000, 'balance' => 0, 'refundable' => 0]);
        expect($this->getJson("/api/accounts/parties/{$this->party->id}/balance?except_payment_id={$id}")->json('data.refundable'))->toEqual(30000);
        // A refund over it is allowed (user, 2026-12-31): the party then owes more.
        $refund(5000)->assertCreated();
        expect($balance())->toMatchArray(['refunded' => 35000, 'balance' => -5000, 'refundable' => 0]);

        // A charge entered by hand (Add receivable) counts once approved, as on the ledger.
        $this->postJson("/api/accounts/parties/{$this->party->id}/transactions", ['date' => '2026-12-11', 'type' => 'receivable', 'amount' => 20000, 'note' => 'Ticket'])->assertCreated();
        expect($balance())->toMatchArray(['other' => 0, 'balance' => -5000]);
        approveAllAccountsEntries();
        expect($balance())->toMatchArray(['other' => 20000, 'balance' => -25000]);
        $this->postJson("/api/accounts/parties/{$this->party->id}/transactions", ['date' => '2026-12-11', 'type' => 'receivable', 'amount' => 999])->assertCreated();
        expect($balance())->toMatchArray(['other' => 20000, 'balance' => -25000]);

        // The same balance on both reports (the accounts head's).
        Sanctum::actingAs($this->head);
        $step = $this->getJson('/api/payment-report/steps?country_code=MY')->assertOk();
        expect($step->json('data.0.balance'))->toMatchArray(['received' => 1280000, 'refunded' => 35000, 'charged' => 1250000, 'other' => 20000, 'balance' => -25000])
            ->and($step->json('totals.received'))->toEqual(1280000)
            ->and($step->json('totals.balance'))->toEqual(-25000);
        expect($this->getJson('/api/payment-report?country_code=MY')->assertOk()->json('data.0.balance.balance'))->toEqual(-25000);
    });

    it('lets what is over on one passport pay the others', function () {
        // Both fit passports pay their Fit, then Fit is lowered to 80,000: 40,000 over.
        ($this->receipt)([$this->fit->id, $this->fitOnly->id], 200000)->assertCreated();
        Sanctum::actingAs($this->head);
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id,
            'steps' => ['medical' => 80000, 'calling' => 150000, 'visa' => 300000],
        ])->assertOk();

        $row = $this->getJson('/api/payment-report/steps?country_code=MY')->assertOk()->json('data.0');
        // Owed: 80,000 × 2 + 2,30,000 + 8,00,000 = 11,90,000; all of the 2,00,000 counts.
        expect($row)->toMatchArray(['total' => 1190000.0, 'paid' => 200000.0, 'ahead' => 0.0])
            ->and(collect($row['steps'])->sum('due'))->toEqual(990000)
            ->and($row['steps']['medical'])->toMatchArray(['total' => 320000.0, 'paid' => 200000.0, 'due' => 120000.0]);
        // The step cells add up to the payment report's due now, and to the ledger.
        expect($this->getJson('/api/payment-report?country_code=MY')->json('summary.due_now'))->toEqual(990000);
        approveAllAccountsEntries();
        PassportLedger::syncAll();
        expect($this->getJson("/api/accounts/parties/{$this->party->id}/ledger")->json('closing_balance'))->toEqual(990000);
    });

    it('keeps the step amounts apart from the party rate, for all its companies, within the price, and removable', function () {
        Sanctum::actingAs($this->head);
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id,
            'steps' => ['medical' => 500000, 'calling' => 150000, 'visa' => 300000],
        ])->assertUnprocessable()->assertJsonValidationErrors(['steps' => 'more than the lowest price of this party\'s passports (৳800,000.00)']);

        // The party rate list has no step amounts; the step payments list has them, with Flight's price.
        expect(collect($this->getJson('/api/payment-report/rates')->json('references'))->first())->not->toHaveKey('steps');
        $this->getJson('/api/payment-report/step-rates')->assertOk()
            ->assertJsonPath('data.0.steps', ['medical' => 100000, 'calling' => 150000, 'visa' => 300000])
            ->assertJsonPath('data.0.price_low', 800000)
            ->assertJsonPath('data.0.price_high', 800000)
            ->assertJsonPath('data.0.passports', 5)
            ->assertJsonPath('data.0.company', null);

        // The same step payment for another company of the party: a fit passport there owes Fit.
        $other = Company::factory()->create(['country_code' => 'MY', 'rate' => 600000]);
        $there = PassportEntry::factory()->create(['reference_id' => $this->party->id, 'company_id' => $other->id, 'country_code' => 'BD']);
        DB::table('passport_entries')->where('id', $there->id)->update(['current_stage' => 'calling', 'stage_status' => 'waiting']);
        Sanctum::actingAs($this->staff);
        $passports = collect($this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")->json('data'))
            ->flatMap(fn (array $group) => $group['passports'])->keyBy('id');
        expect($passports[$there->id])->toMatchArray(['price' => 600000.0, 'due' => 100000.0]);
        Sanctum::actingAs($this->head);

        // Changing the party rate keeps the step amounts.
        $this->putJson('/api/payment-report/rates/references', [
            'party_id' => $this->party->id, 'company_id' => $this->company->id, 'rate' => 900000,
        ])->assertOk();
        $this->getJson('/api/payment-report/step-rates')->assertJsonPath('data.0.steps.medical', 100000);

        // Removed: the fit passport owes its whole price at once.
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id, 'steps' => null,
        ])->assertOk();
        $this->getJson('/api/payment-report/step-rates')->assertJsonCount(0, 'data');
        Sanctum::actingAs($this->staff);
        $passports = collect($this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")->json('data'))
            ->flatMap(fn (array $group) => $group['passports'])->keyBy('id');
        expect($passports[$this->fit->id]['due'])->toEqual(800000);
        // Only the accounts head sets them.
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id, 'steps' => null,
        ])->assertForbidden();
    });
    it('lets one company have its own step amounts, used instead of the all-companies ones', function () {
        $other = Company::factory()->create(['name' => 'Other Co', 'country_code' => 'MY', 'rate' => 600000]);
        $there = PassportEntry::factory()->create(['reference_id' => $this->party->id, 'company_id' => $other->id, 'country_code' => 'BD']);
        DB::table('passport_entries')->where('id', $there->id)->update(['current_stage' => 'visa', 'stage_status' => 'waiting']);
        $due = function (int $id) {
            Sanctum::actingAs($this->staff);
            $passports = collect($this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")->json('data'))
                ->flatMap(fn (array $group) => $group['passports'])->keyBy('id');
            Sanctum::actingAs($this->head);

            return $passports[$id]['due'];
        };
        // All companies: Fit 1,00,000 + Calling 1,50,000 done.
        expect($due($there->id))->toEqual(250000);

        Sanctum::actingAs($this->head);
        // Not more than the lowest price of this company's passports (6,00,000).
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id, 'company_id' => $other->id,
            'steps' => ['medical' => 300000, 'calling' => 200000, 'visa' => 200000],
        ])->assertJsonValidationErrors(['steps' => 'passports for this company (৳600,000.00)']);
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id, 'company_id' => $other->id,
            'steps' => ['medical' => 50000, 'calling' => 70000, 'visa' => 100000],
        ])->assertOk();

        // Its own amounts for that company; the first company keeps the all-companies ones.
        expect($due($there->id))->toEqual(120000)
            ->and($due($this->fit->id))->toEqual(100000);
        $list = $this->getJson('/api/payment-report/step-rates')->assertOk()->assertJsonCount(2, 'data');
        expect($list->json('data.0'))->toMatchArray(['company' => null, 'passports' => 5])
            ->and($list->json('data.1.company'))->toMatchArray(['id' => $other->id, 'name' => 'Other Co'])
            ->and($list->json('data.1'))->toMatchArray(['passports' => 1, 'price_low' => 600000.0]);
        // The step report uses the company's amounts.
        $row = collect($this->getJson('/api/payment-report/steps?country_code=MY')->json('data'))
            ->firstWhere('company.id', $other->id);
        expect($row['steps']['medical']['rate'])->toEqual(50000)
            ->and($row['steps']['calling']['rate'])->toEqual(70000);

        // Removed for the company: back to the all-companies amounts.
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id, 'company_id' => $other->id, 'steps' => null,
        ])->assertOk();
        expect($due($there->id))->toEqual(250000);
        $this->getJson('/api/payment-report/step-rates')->assertJsonCount(1, 'data');
    });
    it('lists only references with a fit passport for the company', function () {
        // Another party whose passport is not fit yet: not in the step report.
        $waiting = Party::factory()->create(['name' => 'Not Fit Yet Travels']);
        $passport = PassportEntry::factory()->create(['reference_id' => $waiting->id, 'company_id' => $this->company->id, 'country_code' => 'BD', 'price' => 500000]);
        DB::table('passport_entries')->where('id', $passport->id)->update(['current_stage' => 'medical', 'stage_status' => 'pending']);

        Sanctum::actingAs($this->head);
        $rows = collect($this->getJson('/api/payment-report/steps?country_code=MY')->assertOk()->json('data'));
        expect($rows->pluck('reference.id')->all())->toBe([$this->party->id])
            ->and($rows->first()['steps']['medical']['qty'])->toBe(4);
    });
});

<?php

use App\Models\Company;
use App\Models\Party;
use App\Models\PartyTransaction;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\RecruitmentAgent;
use App\Models\User;
use App\Services\MedicalService;
use App\Support\PartyBalance;
use App\Support\StepCharges;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Medical slip charge (user, 2026-12-31): every reference pays a fixed amount (৳3,700 to start)
 * for each slip issued, on top of the passport price; still owed when unfit or returned; only
 * clearing the slip removes it. The accounts head changes the amount, for new slips only.
 */
beforeEach(function () {
    $this->head = User::factory()->accountsHead()->create();
    $this->party = Party::factory()->agency()->create(['name' => 'AL-DUSHARY']);
    $this->company = Company::factory()->create(['name' => 'NSK', 'country_code' => 'MY', 'rate' => 450000]);
    $agent = new RecruitmentAgent(['name' => 'Tania Overseas', 'rl_number' => 'RL-9001']);
    $agent->is_active = true;
    $agent->save();
    $this->passports = PassportEntry::factory()->withoutAgent()->count(3)->create([
        'reference_id' => $this->party->id, 'company_id' => $this->company->id, 'passport_received_date' => '2026-03-01',
    ]);
    Sanctum::actingAs(User::factory()->dataEntry()->create());
    $this->postJson('/api/data-entry/agent-assignments/bulk', [
        'passport_ids' => $this->passports->pluck('id')->all(), 'recruitment_agent_id' => $agent->id, 'assigned_date' => '2026-04-01',
    ])->assertOk();
    PassportAgentAssignment::query()->whereIn('passport_entry_id', $this->passports->pluck('id'))->update(['status' => 'approved']);
    $this->slip = fn (array $passports, string $date) => $this->postJson('/api/data-entry/medical-slips/bulk', [
        'passport_ids' => collect($passports)->pluck('id')->all(), 'medical_slip_date' => $date,
    ])->assertOk();
    $this->lines = fn () => PartyTransaction::query()->where('party_id', $this->party->id)->where('step_key', 'slip')->orderBy('passport_entry_id')->get();
});

it('charges the reference ৳3,700 for each slip issued, dated the slip date', function () {
    expect(StepCharges::slipRate())->toBe(3700.0);
    ($this->slip)([$this->passports[0], $this->passports[1]], '2026-04-20');

    expect($this->passports[0]->fresh()->slip_charge)->toBe('3700.00')
        ->and($this->passports[2]->fresh()->slip_charge)->toBeNull()
        ->and(($this->lines)()->map(fn ($l) => [(string) $l->amount, $l->date->toDateString(), $l->status->value])->all())
        ->toBe([['3700.00', '2026-04-20', 'approved'], ['3700.00', '2026-04-20', 'approved']])
        // Not fit yet: only the slips are owed, on top of the price.
        ->and(PartyBalance::of([$this->party->id])[$this->party->id]['charged'])->toEqual(7400);

    // Unfit: the slip is still owed.
    DB::table('passport_entries')->where('id', $this->passports[0]->id)->update(['current_stage' => 'medical', 'stage_status' => 'unfit']);
    expect(app(StepCharges::class)->dueCost($this->passports[0]->fresh()))->toEqual(3700);
    // Fit, no step amounts: the whole price and the slip.
    DB::table('passport_entries')->where('id', $this->passports[1]->id)->update(['current_stage' => 'medical', 'stage_status' => 'fit']);
    expect(app(StepCharges::class)->dueCost($this->passports[1]->fresh()))->toEqual(453700)
        ->and(app(StepCharges::class)->breakdown($this->passports[1]->fresh()))->toEqual(['slip' => 3700, 'medical' => 450000]);
});

it('lets the accounts head change it, for new slips only', function () {
    ($this->slip)([$this->passports[0]], '2026-04-20');
    $this->putJson('/api/payment-report/slip-charge', ['amount' => 4000])->assertForbidden();
    Sanctum::actingAs($this->head);
    $this->putJson('/api/payment-report/slip-charge', ['amount' => 4000])->assertOk()->assertJsonPath('slip_charge', 4000);
    $this->getJson('/api/payment-report/slip-charge')->assertOk()->assertJsonPath('slip_charge', 4000);

    Sanctum::actingAs(User::factory()->dataEntry()->create());
    ($this->slip)([$this->passports[1]], '2026-04-22');
    expect(($this->lines)()->map(fn ($l) => (string) $l->amount)->all())->toBe(['3700.00', '4000.00']);
});

it('removes the charge only when the slip is cleared; editing the date moves it', function () {
    ($this->slip)([$this->passports[0]], '2026-04-20');
    $medical = app(MedicalService::class);
    $medical->updateSlip($this->passports[0]->fresh(), ['medical_slip_date' => '2026-04-25']);
    expect(($this->lines)()->first()->date->toDateString())->toBe('2026-04-25')
        ->and($this->passports[0]->fresh()->slip_charge)->toBe('3700.00');

    $medical->updateSlip($this->passports[0]->fresh(), ['medical_slip_date' => null]);
    expect(($this->lines)())->toHaveCount(0)
        ->and($this->passports[0]->fresh()->slip_charge)->toBeNull();
});

it('shows the slips on the step payment page and the ledger', function () {
    ($this->slip)([$this->passports[0], $this->passports[1]], '2026-04-20');
    Sanctum::actingAs($this->head);

    $row = $this->getJson('/api/payment-report/steps')->assertOk()->json('data.0');
    expect($row['steps']['slip'])->toMatchArray(['qty' => 2, 'rate' => 3700, 'total' => 7400, 'paid' => 0, 'due' => 7400])
        ->and($row['due'])->toEqual(7400)
        ->and($this->getJson('/api/payment-report/steps')->json('steps.0'))->toBe(['key' => 'slip', 'label' => 'MYGRAM slip']);

    $lines = collect($this->getJson("/api/accounts/parties/{$this->party->id}/ledger")->assertOk()->json('lines'));
    $slip = $lines->firstWhere('step_key', 'slip');
    expect($slip['note'])->toBe('MYGRAM slip · NSK · 2 × 3,700.00')
        ->and($slip['passports'])->toHaveCount(2);
});

it('shows the MYGRAM slip charges on the reference payment report, apart from the visa price', function () {
    ($this->slip)([$this->passports[0], $this->passports[1]], '2026-04-20');
    Sanctum::actingAs($this->head);

    $response = $this->getJson("/api/payment-report?reference_id={$this->party->id}")->assertOk();
    expect($response->json('summary'))->toMatchArray(['price_total' => 1350000, 'slip_total' => 7400, 'slip_count' => 2])
        ->and($response->json('data.0'))->toMatchArray(['price_total' => 1350000, 'slip_total' => 7400, 'slip_count' => 2])
        ->and($response->json('data.0.companies.0'))->toMatchArray(['slip_total' => 7400, 'slip_count' => 2])
        ->and(collect($response->json('data.0.companies.0.passports'))->pluck('slip_charge')->sort()->values()->all())->toEqual([0, 3700, 3700]);
});

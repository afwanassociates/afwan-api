<?php

use App\Enums\StepStatus;
use App\Models\MedicalRecord;
use App\Models\PassportEntry;
use App\Models\PassportReturn;
use App\Models\PassportStepRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01 10:00', 'Asia/Dhaka')->utc());
});

/**
 * A passport at Visa → Pending, or with its flight confirmed.
 */
function bulkReturnPassport(bool $confirmed = false): PassportEntry
{
    $passport = PassportEntry::factory()->withMedicalSlip('2026-01-10')->create([
        'passport_expiry_date' => '2035-01-01',
        'entry_mode' => 'online',
    ]);
    MedicalRecord::factory()->for($passport)->on('2026-04-01')->create();
    PassportStepRecord::factory()->for($passport)->step('calling')->on('2026-04-02')
        ->create(['details' => ['receive_date' => '2026-04-02', 'issue_date' => '2026-04-01'], 'valid_until' => '2026-10-01']);
    if (! $confirmed) {
        PassportStepRecord::factory()->for($passport)->step('visa')->status(StepStatus::InProcess)->on('2026-04-03')->create(['reference_no' => null]);

        return $passport->fresh();
    }
    PassportStepRecord::factory()->for($passport)->step('visa')->status(StepStatus::Completed)->on('2026-04-03')
        ->create(['reference_no' => null, 'details' => ['issue_date' => '2026-04-03'], 'valid_until' => '2026-10-03']);
    PassportStepRecord::factory()->for($passport)->step('bmet')->status(StepStatus::Completed)->on('2026-04-04')
        ->create(['reference_no' => null, 'details' => ['training_certificate_date' => '2026-03-20', 'finger_date' => '2026-03-25']]);
    PassportStepRecord::factory()->for($passport)->step('flight')->status(StepStatus::Completed)->flight('2026-05-20', '2026-04-28')->create();

    return $passport->fresh();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bulkReturnPayload(array $ids, array $overrides = []): array
{
    return [
        'passport_ids' => $ids,
        'return_date' => '2026-04-30',
        'receiver_name' => '  Rahim   Uddin ',
        'receiver_phone' => '01711000000',
        'remarks' => 'Reference collected them',
        ...$overrides,
    ];
}

describe('returning many passports at once', function () {
    it('returns each with the same receiver and date, at the step it was at', function () {
        $visa = bulkReturnPassport();
        $entered = PassportEntry::factory()->create();
        $head = User::factory()->operationHead()->create();
        Sanctum::actingAs($head);

        $this->postJson('/api/data-entry/passports/returns/bulk', bulkReturnPayload([$visa->id, $entered->id]))
            ->assertOk()
            ->assertJsonCount(2, 'data.updated')
            ->assertJsonPath('data.updated.0.passport_number', $visa->passport_number)
            ->assertJsonPath('data.skipped', []);

        foreach ([$visa, $entered] as $passport) {
            $return = PassportReturn::query()->where('passport_entry_id', $passport->id)->sole();
            expect($passport->fresh()->current_return_id)->toBe($return->id)
                ->and($return->receiver_name)->toBe('Rahim Uddin')
                ->and($return->return_date->toDateString())->toBe('2026-04-30')
                ->and($return->returned_by)->toBe($head->id);
        }
        expect(PassportReturn::query()->where('passport_entry_id', $visa->id)->value('stage'))->toBe('visa');
    });

    it('skips, with the reason, passports already returned or with the flight confirmed', function () {
        $ok = bulkReturnPassport();
        $returned = bulkReturnPassport();
        $flown = bulkReturnPassport(confirmed: true);
        Sanctum::actingAs(User::factory()->operationHead()->create());
        $this->postJson("/api/data-entry/passports/{$returned->id}/return", bulkReturnPayload([]))->assertOk();

        $this->postJson('/api/data-entry/passports/returns/bulk', bulkReturnPayload([$ok->id, $returned->id, $flown->id, 999999]))
            ->assertOk()
            ->assertJsonPath('data.updated.*.id', [$ok->id])
            ->assertJsonPath('data.skipped.*.id', [$returned->id, $flown->id, 999999])
            ->assertJsonPath('data.skipped.0.reason', 'This passport is already returned.')
            ->assertJsonPath('data.skipped.1.reason', 'A passport cannot be returned once its flight is confirmed.')
            ->assertJsonPath('data.skipped.2.reason', 'This passport was not found.');

        expect(PassportReturn::query()->where('passport_entry_id', $returned->id)->count())->toBe(1)
            ->and($flown->fresh()->current_return_id)->toBeNull();
    });

    it('needs the passports, the receiver, the phone and a date not in the future', function () {
        Sanctum::actingAs(User::factory()->operationHead()->create());

        $this->postJson('/api/data-entry/passports/returns/bulk', bulkReturnPayload([], [
            'receiver_name' => '',
            'receiver_phone' => '',
            'return_date' => '2026-05-02',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['passport_ids', 'receiver_name', 'receiver_phone', 'return_date']);
    });

    it('is for the operations head only', function (string $role) {
        $passport = bulkReturnPassport();
        Sanctum::actingAs(User::factory()->{$role}()->create());

        $this->postJson('/api/data-entry/passports/returns/bulk', bulkReturnPayload([$passport->id]))->assertForbidden();
        $this->postJson('/api/data-entry/passports/returns/bulk-undo', ['passport_ids' => [$passport->id]])->assertForbidden();

        expect($passport->fresh()->current_return_id)->toBeNull();
    })->with(['dataEntry', 'admin', 'accounts']);
});

describe('undoing many returns at once', function () {
    it('puts each back where it was and keeps the returns in the history as undone', function () {
        $a = bulkReturnPassport();
        $b = bulkReturnPassport();
        $notReturned = bulkReturnPassport();
        $head = User::factory()->operationHead()->create();
        Sanctum::actingAs($head);
        $this->postJson('/api/data-entry/passports/returns/bulk', bulkReturnPayload([$a->id, $b->id]))->assertOk();

        $this->postJson('/api/data-entry/passports/returns/bulk-undo', ['passport_ids' => [$a->id, $b->id, $notReturned->id]])
            ->assertOk()
            ->assertJsonPath('data.updated.*.id', [$a->id, $b->id])
            ->assertJsonPath('data.skipped.0.id', $notReturned->id)
            ->assertJsonPath('data.skipped.0.reason', 'This passport is not returned, so there is nothing to undo.');

        foreach ([$a, $b] as $passport) {
            expect($passport->fresh()->current_return_id)->toBeNull()
                ->and($passport->fresh()->current_stage)->toBe('visa')
                ->and(PassportReturn::query()->where('passport_entry_id', $passport->id)->sole()->undone_by)->toBe($head->id);
        }
        expect($this->getJson('/api/data-entry/steps/visa/passports?tab=pending&per_page=100')->json('data.*.id'))
            ->toContain($a->id, $b->id);
    });
});

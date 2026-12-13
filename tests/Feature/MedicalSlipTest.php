<?php

use App\Models\Company;
use App\Models\MedicalCenter;
use App\Models\MedicalRecord;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\PassportStepRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Today in Dhaka is 2026-05-01 (00:30), while UTC is still on 2026-04-30.
 */
beforeEach(function () {
    // These tests are about the medical slip, not agents: every new passport gets an
    // approved recruitment agent, which the slip needs.
    PassportEntry::created(fn (PassportEntry $passport) => approveAgentFor($passport));
    Carbon::setTestNow(Carbon::parse('2026-05-01 00:30', 'Asia/Dhaka')->utc());
});

/**
 * IDs in the passport list for the given query string.
 *
 * @return list<int>
 */
function slipListIds(string $query = ''): array
{
    return test()->getJson("/api/data-entry/passports?per_page=100&{$query}")->assertOk()->json('data.*.id');
}

/**
 * IDs in the medical queue.
 *
 * @return list<int>
 */
function slipQueueIds(): array
{
    return test()->getJson('/api/data-entry/medical/queue?per_page=100')->assertOk()->json('data.*.id');
}

function meem(): MedicalCenter
{
    return MedicalCenter::query()->where('name', 'Meem Medical Center')->sole();
}

describe('medical pending only after the slip date', function () {
    it('follows a passport from creation, through the slip date, to its result', function () {
        $clerk = User::factory()->dataEntry()->create();
        Sanctum::actingAs($clerk);

        // A new passport: medical not started, at the Passport stage, not pending.
        $id = $this->postJson('/api/data-entry/passports', [
            'passport_name' => 'Md Karim Ali',
            'passport_number' => 'AB1234567',
            'country_code' => 'BD',
            'date_of_birth' => '1995-04-12',
            'reference_id' => Party::factory()->create()->id,
            'company_id' => Company::factory()->create()->id,
            'passport_received_date' => '2026-04-10',
            'passport_expiry_date' => '2031-04-10',
            'scan' => fakeScan(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.medical_status', 'not_started')
            ->assertJsonPath('data.current_stage', 'passport')
            ->assertJsonPath('data.stage_status', 'not_started')
            ->assertJsonPath('data.workflow.current_step', 'passport')
            ->assertJsonPath('data.medical_slip', ['date' => null, 'medical_center' => null])
            ->json('data.id');

        expect(slipListIds())->toBe([$id])
            ->and(slipListIds('stage=passport'))->toBe([$id])
            ->and(slipListIds('medical_status=not_started'))->toBe([$id])
            ->and(slipListIds('medical_status=pending'))->toBe([])
            ->and(slipQueueIds())->toBe([]);

        // Saving the slip date moves it into Medical Pending.
        $this->patchJson("/api/data-entry/passports/{$id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-15',
            // No longer recorded: ignored.
            'medical_slip_no' => 'MG-2026-0042',
            'medical_center_id' => meem()->id,
        ], $id))
            ->assertOk()
            ->assertJsonPath('data.medical_status', 'pending')
            ->assertJsonPath('data.current_stage', 'medical')
            ->assertJsonPath('data.stage_status', 'pending')
            ->assertJsonPath('data.medical_slip', [
                'date' => '2026-04-15',
                'medical_center' => ['id' => meem()->id, 'name' => 'Meem Medical Center'],
            ]);

        expect(slipListIds('medical_status=pending'))->toBe([$id])
            ->and(slipListIds('stage=medical&stage_status=pending'))->toBe([$id])
            ->and(slipListIds('medical_status=not_started'))->toBe([])
            ->and(slipQueueIds())->toBe([$id])
            ->and(PassportEntry::find($id)->stage_status_date->toDateString())->toBe('2026-04-15');

        // Recording the result takes it out of pending; the slip stays on the passport.
        recordMedical($id, '2026-04-20', 'fit')
            ->assertCreated()
            ->assertJsonPath('passport.medical_status', 'fit');

        expect(slipListIds('medical_status=pending'))->toBe([])
            ->and(slipQueueIds())->toBe([]);

        $this->getJson("/api/data-entry/passports/{$id}")
            // Fit stays at Medical until marked Online.
            ->assertJsonPath('data.current_stage', 'medical')
            ->assertJsonPath('data.stage_status', 'fit')
            ->assertJsonPath('data.medical_slip.date', '2026-04-15')
            ->assertJsonMissingPath('data.medical_slip.no')
            ->assertJsonPath('data.current_medical.medical_date', '2026-04-20');
    });

    it('refuses a medical result without a slip date', function () {
        $passport = PassportEntry::factory()->create();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        // Neither the medical date nor the result can come before the slip date.
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-date", ['medical_date' => '2026-04-20'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['medical_date' => 'Enter the medical slip date before the medical date.']);
        $this->postJson("/api/data-entry/passports/{$passport->id}/medical-result", ['result' => 'unfit'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['medical_slip_date' => 'Enter the medical slip date before recording the medical result.']);

        expect(MedicalRecord::count())->toBe(0)
            ->and($passport->fresh()->current_stage)->toBe('passport');
    });

    it('allows clearing the slip date only before a result is recorded', function () {
        $passport = PassportEntry::factory()->withMedicalSlip('2026-04-15')->create();
        Sanctum::actingAs(User::factory()->operationHead()->create());

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => null], $passport->id))
            ->assertOk()
            ->assertJsonPath('data.medical_status', 'not_started')
            ->assertJsonPath('data.current_stage', 'passport');

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-16'], $passport->id))->assertOk();
        recordMedical($passport->id, '2026-04-20', 'unfit')->assertCreated();

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => null], $passport->id))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['medical_slip_date' => 'The medical slip date cannot be cleared once a medical result is recorded.']);

        // Changing the date (not clearing it) is still fine.
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-17'], $passport->id))
            ->assertOk()
            ->assertJsonPath('data.medical_slip.date', '2026-04-17')
            ->assertJsonPath('data.medical_status', 'unfit');
    });

    it('lets only the operations head undo Pending medical back to the Passport Entry list', function () {
        $center = MedicalCenter::factory()->create();
        $passport = PassportEntry::factory()->withMedicalSlip('2026-04-15')->create(['medical_center_id' => $center->id]);
        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-date", ['medical_date' => '2026-04-20'])->assertOk();

        // The data entry team edits the slip but cannot take it back.
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => null], $passport->id))->assertForbidden();
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-16', 'medical_center_id' => $center->id], $passport->id))->assertOk();
        expect($passport->fresh()->medical_slip_date->format('Y-m-d'))->toBe('2026-04-16');

        Sanctum::actingAs(User::factory()->operationHead()->create());
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => null, 'medical_center_id' => $center->id], $passport->id))
            ->assertOk()
            ->assertJsonPath('data.medical_status', 'not_started')
            ->assertJsonPath('data.current_stage', 'passport');

        // Nothing of the slip is left behind: a new slip starts clean.
        expect(DB::table('passport_entries')->where('id', $passport->id)->first(['medical_slip_date', 'medical_center_id', 'medical_date']))
            ->toEqual((object) ['medical_slip_date' => null, 'medical_center_id' => null, 'medical_date' => null]);
    });

    it('changes nothing else on the passport', function () {
        $creator = User::factory()->dataEntry()->create();
        $passport = PassportEntry::factory()->createdBy($creator)->create(['passport_name' => 'Old Name']);
        $before = DB::table('passport_entries')->where('id', $passport->id)->first();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        Carbon::setTestNow(Carbon::parse('2026-05-01 10:00', 'Asia/Dhaka')->utc());
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-15',
            'passport_name' => 'New Name',
            'updated_by' => 999,
        ], $passport->id))->assertOk();

        $after = DB::table('passport_entries')->where('id', $passport->id)->first();

        expect($after->passport_name)->toBe('OLD NAME')
            ->and($after->updated_by)->toBe($before->updated_by)
            ->and($after->updated_at)->toBe($before->updated_at)
            ->and($after->medical_slip_date)->toBe('2026-04-15');
    });

    it('validates the slip', function (array $payload, string $field) {
        MedicalCenter::query()->where('name', 'Zain Medical Center')->update(['is_active' => false]);
        $passport = PassportEntry::factory()->create();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $payload = array_map(fn ($value) => $value === '__zain' ? MedicalCenter::where('name', 'Zain Medical Center')->value('id') : $value, $payload);

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    })->with([
        'date missing' => [['medical_center_id' => null], 'medical_slip_date'],
        'bad date' => [['medical_slip_date' => '15-04-2026'], 'medical_slip_date'],
        'inactive centre' => [['medical_slip_date' => '2026-04-15', 'medical_center_id' => '__zain'], 'medical_center_id'],
        'unknown centre' => [['medical_slip_date' => '2026-04-15', 'medical_center_id' => 999999], 'medical_center_id'],
    ]);

    it('still accepts the passport\'s current centre after it is deactivated', function () {
        $center = meem();
        $passport = PassportEntry::factory()->withMedicalSlip()->create(['medical_center_id' => $center->id]);
        $center->is_active = false;
        $center->save();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15', 'medical_center_id' => $center->id], $passport->id))
            ->assertOk()
            ->assertJsonPath('data.medical_slip.medical_center.name', 'Meem Medical Center');
    });

    it('lets only data entry save the slip, not admins or anyone else', function () {
        $passport = PassportEntry::factory()->create();

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertUnauthorized();

        Sanctum::actingAs(User::factory()->accounts()->create());
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertForbidden();

        // Admins are out of passport entry; only data entry sets the slip.
        foreach (['admin', 'superAdmin'] as $role) {
            Sanctum::actingAs(User::factory()->{$role}()->create());
            $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertForbidden();
        }
        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertOk();
    });

    it('takes only the result: the slip and centre stay on the passport', function () {
        $center = meem();
        $passport = PassportEntry::factory()->withMedicalSlip()->create(['medical_date' => '2026-04-20', 'medical_center_id' => $center->id]);
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->postJson("/api/data-entry/passports/{$passport->id}/medical-result", [
            'result' => 'fit',
            'issue_date' => '2026-04-20', 'expiry_date' => '2026-07-20',
            'slip_no' => 'IGNORED',
            'medical_center_id' => MedicalCenter::factory()->create()->id,
        ])->assertCreated()->assertJsonMissingPath('data.slip_no');

        expect($passport->fresh()->medical_center_id)->toBe($center->id);
    });

    it('lets data entry and the operations head save the slip, and nobody else', function () {
        $passport = PassportEntry::factory()->create();

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertUnauthorized();

        Sanctum::actingAs(User::factory()->accounts()->create());
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertForbidden();

        foreach (['dataEntry', 'operationHead'] as $role) {
            Sanctum::actingAs(User::factory()->{$role}()->create());
            $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload(['medical_slip_date' => '2026-04-15'], $passport->id))->assertOk();
        }
    });
});

describe('counts', function () {
    it('counts not_started under the Passport stage and pending under Medical', function () {
        PassportEntry::factory()->count(2)->create();
        PassportEntry::factory()->withMedicalSlip()->count(3)->create();
        $fit = PassportEntry::factory()->withMedicalSlip()->create();
        MedicalRecord::factory()->for($fit)->on('2026-04-20')->create();
        $unfit = PassportEntry::factory()->withMedicalSlip()->create();
        MedicalRecord::factory()->for($unfit)->unfit()->on('2026-04-20')->create();
        PassportEntry::factory()->create()->delete();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $response = $this->getJson('/api/data-entry/workflow/summary')->assertOk();

        expect($response->json('data.step2'))->toMatchArray(['not_started' => 2, 'pending' => 3, 'fit' => 1, 'unfit' => 1])
            ->and($response->json('data.stages.passport'))->toBe(['total' => 2, 'not_started' => 2])
            // The fit passport is not marked Online: still at Medical.
            ->and($response->json('data.stages.medical'))->toBe(['total' => 5, 'pending' => 3, 'unfit' => 1, 'fit' => 1])
            ->and($response->json('data.stages.calling.waiting'))->toBe(0)
            ->and($response->json('data.step1.total_all'))->toBe(7)
            // The default Passport list: every non-unfit passport, each with its status.
            ->and(collect($this->getJson('/api/data-entry/passports?per_page=100')->json('data.*.medical_status'))->countBy()->all())
            ->toBe(['fit' => 1, 'pending' => 3, 'not_started' => 2]);
    });

    it('counts pending and not_started separately in the company report', function () {
        $company = Company::factory()->create();
        PassportEntry::factory()->count(2)->create(['company_id' => $company->id]);
        PassportEntry::factory()->withMedicalSlip()->create(['company_id' => $company->id]);
        Sanctum::actingAs(User::factory()->accounts()->create());

        expect($this->getJson('/api/reports/companies')->json('data.0'))->toMatchArray([
            // In process: Medical pending to flight done (not the two ready for medical).
            'total' => 3, 'medical_pending' => 1, 'not_started' => 0, 'ready_for_medical' => 2, 'medical_fit' => 0, 'in_process' => 1,
        ]);
    });

    it('loads the medical centres of a passport list without extra queries per passport', function () {
        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $centers = MedicalCenter::query()->pluck('id');

        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/data-entry/passports?medical_status=all&per_page=100')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $create = fn (int $i) => MedicalRecord::factory()
            ->for(PassportEntry::factory()->withMedicalSlip()->state(['medical_center_id' => $centers[$i % $centers->count()]]))
            ->on('2026-04-20')
            ->create();

        foreach (range(1, 2) as $i) {
            $create($i);
        }
        $few = $countQueries();

        foreach (range(3, 9) as $i) {
            $create($i);
        }

        // count + page + country + reference + company + company country
        // + medical centre + current medical + its creator + step records.
        expect($countQueries())->toBe($few)->toBe(15);
    });
});

describe('BMET record on a slipped passport', function () {
    it('keeps the later steps working with the slip on the passport', function () {
        $passport = PassportEntry::factory()->withMedicalSlip()->create(['passport_expiry_date' => '2035-01-01']);
        MedicalRecord::factory()->for($passport)->on('2026-04-01')->create();
        PassportStepRecord::factory()->for($passport)->step('calling')->on('2026-04-02')->create();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->getJson("/api/data-entry/passports/{$passport->id}")
            ->assertJsonPath('data.current_stage', 'visa')
            ->assertJsonPath('data.workflow.steps.1.state', 'passed');
    });
});

describe('the medical date with the slip', function () {
    it('saves the medical date together with the slip, and changes it on edit', function () {
        $passport = PassportEntry::factory()->create(['passport_received_date' => '2026-04-01']);
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-20',
            'medical_center_id' => meem()->id,
            'medical_date' => '2026-04-25',
        ], $passport->id))->assertOk()
            ->assertJsonPath('data.medical_status', 'pending')
            ->assertJsonPath('data.medical_date', '2026-04-25');

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-20',
            'medical_date' => '2026-04-28',
        ], $passport->id))->assertOk()->assertJsonPath('data.medical_date', '2026-04-28');
        expect($passport->fresh()->medical_date->toDateString())->toBe('2026-04-28');
    });

    it('saves a slip with only its date: the medical date and centre come in step 1 of Fit', function () {
        $passport = PassportEntry::factory()->create(['passport_received_date' => '2026-04-01']);
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", ['medical_slip_date' => '2026-04-20'])
            ->assertOk()
            ->assertJsonPath('data.medical_status', 'pending');
        expect($passport->fresh())
            ->medical_slip_date->toDateString()->toBe('2026-04-20')
            ->medical_date->toBeNull()
            ->medical_center_id->toBeNull();
    });

    it('keeps the saved medical date and centre when the slip is edited without them', function () {
        $center = meem();
        $passport = PassportEntry::factory()->withMedicalSlip('2026-04-15')->create(['passport_received_date' => '2026-04-01', 'medical_date' => '2026-04-20', 'medical_center_id' => $center->id]);
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", ['medical_slip_date' => '2026-04-18'])->assertOk();
        expect($passport->fresh())
            ->medical_slip_date->toDateString()->toBe('2026-04-18')
            ->medical_date->toDateString()->toBe('2026-04-20')
            ->medical_center_id->toBe($center->id);
    });

    it('refuses a medical date in the future (Dhaka today)', function () {
        $passport = PassportEntry::factory()->create(['passport_received_date' => '2026-04-01']);
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-20',
            'medical_date' => '2026-05-02',
        ], $passport->id))->assertUnprocessable()->assertJsonValidationErrors('medical_date')->assertJsonMissingValidationErrors('medical_center_id');
        expect($passport->fresh()->medical_slip_date)->toBeNull();
    });

    it('locks the medical date for data entry once a result is recorded', function () {
        $passport = PassportEntry::factory()->withMedicalSlip('2026-04-01')->create(['passport_received_date' => '2026-03-01', 'medical_date' => '2026-04-05']);
        MedicalRecord::factory()->for($passport)->on('2026-04-05')->create();
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        // The same date (unchanged) is fine.
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-01', 'medical_date' => '2026-04-05',
        ], $passport->id))->assertOk();
        $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", slipPayload([
            'medical_slip_date' => '2026-04-01', 'medical_date' => '2026-04-06',
        ], $passport->id))->assertUnprocessable()->assertJsonValidationErrors('medical_date');
    });
});

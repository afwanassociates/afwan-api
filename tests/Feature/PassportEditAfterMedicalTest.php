<?php

use App\Models\PassportActivity;
use App\Models\PassportEntry;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * Data entry edits their own passports only until the medical slip; after that only the
 * operations head edits a passport (to fix a mistake), at any stage.
 */
it('lets data entry edit their own passport before the medical slip', function () {
    $clerk = User::factory()->dataEntry()->create();
    $passport = PassportEntry::factory()->createdBy($clerk)->create();
    Sanctum::actingAs($clerk);

    $this->getJson("/api/data-entry/passports/{$passport->id}")->assertJsonPath('data.can.update', true);
    $this->patchJson("/api/data-entry/passports/{$passport->id}", ['passport_name' => 'Fixed Name'])
        ->assertOk()
        ->assertJsonPath('data.passport_name', 'FIXED NAME');
});

it('locks the passport for data entry once it is in Medical', function () {
    $clerk = User::factory()->dataEntry()->create();
    $passport = PassportEntry::factory()->createdBy($clerk)->withMedicalSlip('2026-04-01')->create(['passport_name' => 'Original']);
    Sanctum::actingAs($clerk);

    $this->getJson("/api/data-entry/passports/{$passport->id}")->assertJsonPath('data.can.update', false);
    $this->patchJson("/api/data-entry/passports/{$passport->id}", ['passport_name' => 'Changed'])->assertForbidden();

    expect($passport->fresh()->passport_name)->toBe('ORIGINAL');
});

it('lets the operations head edit it after the medical slip, logged in the history', function () {
    $passport = PassportEntry::factory()->withMedicalSlip('2026-04-01')->create(['passport_name' => 'Original']);
    $head = User::factory()->operationHead()->create();
    Sanctum::actingAs($head);

    $this->getJson("/api/data-entry/passports/{$passport->id}")->assertJsonPath('data.can.update', true);
    $this->patchJson("/api/data-entry/passports/{$passport->id}", ['passport_name' => 'Corrected', 'passport_number' => 'ZX1234567'])
        ->assertOk()
        ->assertJsonPath('data.passport_name', 'CORRECTED')
        ->assertJsonPath('data.passport_number', 'ZX1234567');

    $log = PassportActivity::query()->where('passport_entry_id', $passport->id)->where('action', 'edit')->sole();
    expect($log->user_id)->toBe($head->id);
});

it('does not let other roles edit after the medical slip', function (string $role) {
    $passport = PassportEntry::factory()->withMedicalSlip('2026-04-01')->create();
    Sanctum::actingAs(User::factory()->{$role}()->create());

    $this->patchJson("/api/data-entry/passports/{$passport->id}", ['passport_name' => 'X'])->assertForbidden();
})->with(['dataEntry', 'admin', 'accounts']);

<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Every staff user (not the super admin) changes their own password.
 */
function changePassword(array $data): TestResponse
{
    return test()->putJson('/api/user/password', $data);
}

it('lets each role change its own password', function (string $role) {
    $user = User::factory()->{$role}()->create(['password' => 'old-secret-1']);
    Sanctum::actingAs($user);

    changePassword([
        'current_password' => 'old-secret-1',
        'password' => 'new-secret-22',
        'password_confirmation' => 'new-secret-22',
    ])->assertNoContent();

    expect(Hash::check('new-secret-22', $user->fresh()->password))->toBeTrue();
})->with(['dataEntry', 'operationHead', 'accountsHead', 'accounts', 'admin']);

it('needs the right current password, a confirmed new one of 8+ characters, and a change', function () {
    $user = User::factory()->dataEntry()->create(['password' => 'old-secret-1']);
    Sanctum::actingAs($user);

    changePassword(['current_password' => 'wrong', 'password' => 'new-secret-22', 'password_confirmation' => 'new-secret-22'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['current_password' => 'The current password is not correct.']);
    changePassword(['current_password' => 'old-secret-1', 'password' => 'new-secret-22', 'password_confirmation' => 'other-secret'])
        ->assertJsonValidationErrors(['password' => 'The new passwords do not match.']);
    changePassword(['current_password' => 'old-secret-1', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertJsonValidationErrors(['password']);
    changePassword(['current_password' => 'old-secret-1', 'password' => 'old-secret-1', 'password_confirmation' => 'old-secret-1'])
        ->assertJsonValidationErrors(['password' => 'The new password must be different from the current one.']);

    expect(Hash::check('old-secret-1', $user->fresh()->password))->toBeTrue();
});

it('signs out the user\'s other sessions and tokens', function () {
    $user = User::factory()->operationHead()->create(['password' => 'old-secret-1']);
    $other = User::factory()->dataEntry()->create();
    DB::table('sessions')->insert([
        ['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ['id' => 'someone-else', 'user_id' => $other->id, 'payload' => '', 'last_activity' => time()],
    ]);
    $user->createToken('phone');
    Sanctum::actingAs($user);

    changePassword(['current_password' => 'old-secret-1', 'password' => 'new-secret-22', 'password_confirmation' => 'new-secret-22'])
        ->assertNoContent();

    expect(DB::table('sessions')->where('id', 'other-device')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'someone-else')->exists())->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
});

it('is not for the super admin (the existing reset stays)', function () {
    $user = User::factory()->superAdmin()->create(['password' => 'old-secret-1']);
    Sanctum::actingAs($user);

    changePassword(['current_password' => 'old-secret-1', 'password' => 'new-secret-22', 'password_confirmation' => 'new-secret-22'])
        ->assertForbidden();
});

it('needs a signed-in user', function () {
    changePassword(['current_password' => 'x', 'password' => 'new-secret-22', 'password_confirmation' => 'new-secret-22'])
        ->assertUnauthorized();
});

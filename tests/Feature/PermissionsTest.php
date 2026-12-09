<?php

use App\Models\Company;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Settings → Permissions: the super admin decides which role opens which page; the server
 * enforces it. Without a change every role keeps its default access.
 */
function savePermissions(array $changes)
{
    return test()->putJson('/api/super-admin/permissions', ['changes' => $changes]);
}

it('is the super admin\'s only', function (string $role) {
    Sanctum::actingAs(User::factory()->{$role}()->create());

    $this->getJson('/api/super-admin/permissions')->assertForbidden();
    savePermissions(['admin' => ['agents.approvals' => true]])->assertForbidden();
})->with(['admin', 'operationHead', 'accountsHead', 'accounts', 'dataEntry']);

it('shows every page with the defaults, before any change', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $pages = collect($this->getJson('/api/super-admin/permissions')->assertOk()->json('data.pages'))->keyBy('key');
    expect($pages)->toHaveCount(count(Permissions::all()))
        ->and($pages['agents.approvals']['roles']['operation_head'])->toBe(['allowed' => true, 'default' => true, 'available' => true])
        ->and($pages['agents.approvals']['roles']['admin'])->toBe(['allowed' => false, 'default' => false, 'available' => true])
        ->and($pages['report.payment']['roles']['accounts_head']['allowed'])->toBeTrue();
});

it('gives a page to another role: the server lets them in, and their login data lists it', function () {
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $this->getJson('/api/operation-head/agent-approvals')->assertForbidden();
    $this->getJson('/api/admin/companies')->assertForbidden();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['admin' => ['agents.approvals' => true, 'manage.companies' => true]])->assertOk();

    Sanctum::actingAs($admin);
    $this->getJson('/api/operation-head/agent-approvals')->assertOk();
    $this->getJson('/api/admin/companies')->assertOk();
    expect($this->getJson('/api/user')->json('data.permissions'))
        ->toContain('agents.approvals', 'manage.companies')
        ->not->toContain('agents.list');
});

it('takes a page away from a role that had it by default', function () {
    $head = User::factory()->operationHead()->create();
    $clerk = User::factory()->dataEntry()->create();
    Sanctum::actingAs($head);
    $this->getJson('/api/operation-head/agent-approvals')->assertOk();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions([
        'operation_head' => ['agents.approvals' => false],
        'data_entry' => ['report.returned_passports' => false],
    ])->assertOk();

    Sanctum::actingAs($head);
    $this->getJson('/api/operation-head/agent-approvals')->assertForbidden();
    // Other pages are untouched.
    $this->getJson('/api/admin/companies')->assertOk();

    Sanctum::actingAs($clerk);
    $this->getJson('/api/reports/returned-passports')->assertForbidden();
    $this->getJson('/api/reports/passports')->assertOk();
});

it('logs and resets the changes', function () {
    $super = User::factory()->superAdmin()->create();
    Sanctum::actingAs($super);

    savePermissions(['accounts' => ['report.companies' => false]])->assertOk()
        ->assertJsonPath('data.changes.0.permission', 'report.companies')
        ->assertJsonPath('data.changes.0.allowed', false);
    expect(DB::table('role_permissions')->count())->toBe(1);

    // Saving the default again removes the stored change.
    savePermissions(['accounts' => ['report.companies' => true]])->assertOk();
    expect(DB::table('role_permissions')->count())->toBe(0)
        ->and(DB::table('permission_changes')->count())->toBe(2);

    savePermissions(['admin' => ['report.payment' => true]])->assertOk();
    $this->postJson('/api/super-admin/permissions/reset')->assertOk();
    expect(DB::table('role_permissions')->count())->toBe(0);

    // Back to the defaults: the super admin has the reports, not the operations pages.
    $this->getJson('/api/payment-report')->assertOk();
    $this->getJson('/api/operation-head/agent-approvals')->assertForbidden();
});

it('refuses unknown roles and pages', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    savePermissions(['nobody' => ['report.companies' => false]])->assertUnprocessable();
    savePermissions(['admin' => ['no.such.page' => true]])->assertUnprocessable();
    expect(DB::table('role_permissions')->count())->toBe(0);
});

it('lets a role given Companies use the company pages', function () {
    $company = Company::factory()->create();
    $accountsHead = User::factory()->accountsHead()->create();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['accounts_head' => ['manage.companies' => true]])->assertOk();

    Sanctum::actingAs($accountsHead);
    $this->getJson('/api/admin/companies')->assertOk();
    $this->patchJson("/api/admin/companies/{$company->id}", ['is_active' => false])->assertOk();
});

it('treats the super admin as a column: no operations pages by default, and they can be given', function () {
    $super = User::factory()->superAdmin()->create();
    Sanctum::actingAs($super);

    $pages = collect($this->getJson('/api/super-admin/permissions')->assertOk()->json('data.pages'))->keyBy('key');
    expect($pages['agents.approvals']['roles']['super_admin']['allowed'])->toBeFalse()
        ->and($pages['report.companies']['roles']['super_admin']['allowed'])->toBeTrue();
    $this->getJson('/api/operation-head/agent-approvals')->assertForbidden();
    $this->getJson('/api/accounts-head/agent-changes')->assertForbidden();
    $this->getJson('/api/admin/companies')->assertForbidden();
    expect($this->getJson('/api/user')->json('data.permissions'))->not->toContain('agents.approvals', 'manage.companies');

    savePermissions(['super_admin' => ['manage.companies' => true]])->assertOk();
    $this->getJson('/api/admin/companies')->assertOk();

    // The Permissions page itself always stays the super admin's.
    savePermissions(['super_admin' => ['report.companies' => false]])->assertOk();
    $this->getJson('/api/super-admin/permissions')->assertOk();
});

/*
| Step 2: actions.
*/

it('lists the actions with the roles each can be given to', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $pages = collect($this->getJson('/api/super-admin/permissions')->assertOk()->json('data.pages'))->keyBy('key');
    expect($pages['passport.return']['roles']['operation_head'])->toBe(['allowed' => true, 'default' => true, 'available' => true])
        ->and($pages['passport.return']['roles']['admin']['available'])->toBeFalse()
        ->and($pages['accounts.approve']['roles']['accounts']['available'])->toBeTrue()
        ->and($pages['reports.export']['roles']['data_entry']['allowed'])->toBeTrue();
});

it('refuses to give an action to a role that does not reach its screen', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    savePermissions(['admin' => ['passport.return' => true]])->assertUnprocessable();
    expect(DB::table('role_permissions')->count())->toBe(0);
});

it('lets data entry return passports once given the action, and stops the operations head when taken away', function () {
    $passport = PassportEntry::factory()->create();
    $clerk = User::factory()->dataEntry()->create();
    $head = User::factory()->operationHead()->create();

    Sanctum::actingAs($clerk);
    $this->getJson("/api/data-entry/passports/{$passport->id}")->assertJsonPath('data.can.return', false);

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions([
        'data_entry' => ['passport.return' => true],
        'operation_head' => ['passport.return' => false],
    ])->assertOk();

    Sanctum::actingAs($head);
    $this->getJson("/api/data-entry/passports/{$passport->id}")->assertJsonPath('data.can.return', false);

    Sanctum::actingAs($clerk);
    $this->getJson("/api/data-entry/passports/{$passport->id}")->assertJsonPath('data.can.return', true);
});

it('lets data entry edit any passport once given "Edit any passport"', function () {
    $passport = PassportEntry::factory()->withMedicalSlip('2026-04-01')->create(['passport_name' => 'Original']);
    $clerk = User::factory()->dataEntry()->create();

    Sanctum::actingAs($clerk);
    $this->patchJson("/api/data-entry/passports/{$passport->id}", ['passport_name' => 'Changed'])->assertForbidden();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['data_entry' => ['passport.edit_any' => true]])->assertOk();

    Sanctum::actingAs($clerk);
    $this->patchJson("/api/data-entry/passports/{$passport->id}", ['passport_name' => 'Changed'])->assertOk();
});

it('stops CSV downloads for a role without "Download CSV exports"', function () {
    $clerk = User::factory()->dataEntry()->create();
    Sanctum::actingAs($clerk);
    $this->get('/api/reports/returned-passports?export=csv')->assertOk();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['data_entry' => ['reports.export' => false]])->assertOk();

    Sanctum::actingAs($clerk);
    $this->get('/api/reports/returned-passports?export=csv')->assertForbidden();
    $this->getJson('/api/reports/returned-passports')->assertOk();
    $this->get('/api/reports/passports?view=overview&export=csv')->assertForbidden();
});

it('takes agent assignment away from data entry, and gives undo agent approval to them', function () {
    $passport = PassportEntry::factory()->create(['passport_received_date' => '2026-03-01']);
    $clerk = User::factory()->dataEntry()->create();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['data_entry' => ['agents.assign' => false, 'agents.undo_approval' => true]])->assertOk();

    Sanctum::actingAs($clerk);
    $this->postJson('/api/data-entry/agent-assignments/bulk', ['passport_ids' => [$passport->id], 'recruitment_agent_id' => 1, 'assigned_date' => '2026-04-01'])
        ->assertOk()->assertJsonCount(0, 'data.updated');
    $this->postJson("/api/operation-head/passports/{$passport->id}/agent-approval/undo")->assertOk();
});

it('lets an accounts user approve entries once given "Approve accounts entries"', function () {
    $accounts = User::factory()->accounts()->create();
    Sanctum::actingAs($accounts);
    expect($this->getJson('/api/accounts/approvals/summary')->json('data.is_approver'))->toBeFalse();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['accounts' => ['accounts.approve' => true], 'admin' => ['accounts.approve' => false]])->assertOk();

    Sanctum::actingAs($accounts);
    expect($this->getJson('/api/accounts/approvals/summary')->json('data.is_approver'))->toBeTrue();
    Sanctum::actingAs(User::factory()->admin()->create());
    expect($this->getJson('/api/accounts/approvals/summary')->json('data.is_approver'))->toBeFalse();
});

/*
| The passport flow and accounts pages, with their buttons.
*/

it('lists the passport flow pages (one per step page) and the accounts pages', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $pages = collect($this->getJson('/api/super-admin/permissions')->assertOk()->json('data.pages'))->keyBy('key');
    expect($pages->keys()->all())->toContain('flow.add_passport', 'flow.entry_list', 'flow.medical', 'flow.step.calling', 'flow.step.flight', 'accounts.cash', 'accounts.prepare')
        ->and($pages['flow.step.calling']['label'])->toBe('Calling / Work Permit')
        ->and($pages['flow.medical']['roles']['admin']['available'])->toBeFalse()
        ->and($pages['accounts.cash']['roles']['data_entry']['available'])->toBeFalse();
});

it('takes a step page and its buttons away from data entry', function () {
    $passport = PassportEntry::factory()->create();
    $clerk = User::factory()->dataEntry()->create();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['data_entry' => [
        'flow.step.visa' => false,
        'flow.medical' => false,
        'flow.add_passport' => false,
        'medical.slip' => false,
    ]])->assertOk();

    Sanctum::actingAs($clerk);
    $this->getJson('/api/data-entry/steps/visa/passports')->assertForbidden();
    $this->getJson('/api/data-entry/steps/calling/passports')->assertOk();
    $this->getJson('/api/data-entry/passports?mode=medical&medical_status=pending')->assertForbidden();
    $this->getJson('/api/data-entry/passports?stage=passport')->assertOk();
    $this->postJson('/api/data-entry/passports', [])->assertForbidden();
    $this->patchJson("/api/data-entry/passports/{$passport->id}/medical-slip", ['medical_slip_date' => '2026-04-20'])->assertForbidden();
    expect($this->getJson('/api/user')->json('data.permissions'))
        ->not->toContain('flow.step.visa', 'flow.medical')
        ->toContain('flow.step.calling', 'flow.entry_list');

    // Other roles keep their read-only step lists.
    Sanctum::actingAs(User::factory()->accounts()->create());
    $this->getJson('/api/data-entry/steps/visa/passports')->assertOk();
});

it('takes Cash Management away from accounts users, keeping the party list for other pages', function () {
    $accounts = User::factory()->accounts()->create();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['accounts' => ['accounts.cash' => false, 'accounts.prepare' => false]])->assertOk();

    Sanctum::actingAs($accounts);
    $this->getJson('/api/accounts/cash-book')->assertForbidden();
    $this->getJson('/api/accounts/cash-receipts')->assertForbidden();
    $this->getJson('/api/accounts/parties')->assertOk();
    $this->getJson('/api/accounts/owner-loans')->assertOk();
});

it('lets an accounts user set prices once given "Set passport prices"', function () {
    $company = Company::factory()->create();
    $accounts = User::factory()->accounts()->create();
    Sanctum::actingAs($accounts);
    $this->putJson("/api/payment-report/rates/companies/{$company->id}", ['rate' => 1000])->assertForbidden();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['accounts' => ['accounts.set_prices' => true, 'accounts.party_rates' => true]])->assertOk();

    Sanctum::actingAs($accounts);
    $this->getJson('/api/payment-report/rates')->assertOk();
    // Past the permission check (the rate itself is validated as before).
    expect($this->putJson("/api/payment-report/rates/companies/{$company->id}", ['rate' => 1000])->status())->not->toBe(403);
});

it('lists each page with its own actions right under it', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $keys = array_column($this->getJson('/api/super-admin/permissions')->assertOk()->json('data.pages'), 'key');
    $after = fn (string $page, string $action) => array_search($action, $keys, true) > array_search($page, $keys, true);

    expect($keys[array_search('flow.medical', $keys, true) + 1])->toBe('medical.result')
        ->and($keys[array_search('report.returned_passports', $keys, true) + 1])->toBe('passport.undo_return')
        ->and($keys[array_search('accounts.cash', $keys, true) + 1])->toBe('accounts.prepare')
        ->and($after('flow.step.flight', 'steps.record'))->toBeTrue()
        ->and($keys[0])->toBe('report.payment');
});

it('shows the dashboard Accounts summary to the accounts team, and takes it away when switched off', function () {
    $accounts = User::factory()->accounts()->create();
    $operations = User::factory()->operationHead()->create();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    $pages = collect($this->getJson('/api/super-admin/permissions')->assertOk()->json('data.pages'))->keyBy('key');
    expect($pages['accounts.summary']['label'])->toBe('Accounts summary (dashboard)')
        ->and($pages['accounts.summary']['roles']['accounts'])->toBe(['allowed' => true, 'default' => true, 'available' => true]);

    Sanctum::actingAs($accounts);
    $this->getJson('/api/finance/summary')->assertOk();
    Sanctum::actingAs($operations);
    $this->getJson('/api/finance/summary')->assertForbidden();

    Sanctum::actingAs(User::factory()->superAdmin()->create());
    savePermissions(['accounts' => ['accounts.summary' => false], 'operation_head' => ['accounts.summary' => true]])->assertOk();

    Sanctum::actingAs($accounts);
    $this->getJson('/api/finance/summary')->assertForbidden();
    Sanctum::actingAs($operations);
    $this->getJson('/api/finance/summary')->assertOk();
});

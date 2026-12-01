<?php

use App\Enums\UserRole;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

describe('role hierarchy', function () {
    it('lets each role into its own areas only', function (string $role, array $allowed) {
        Sanctum::actingAs(User::factory()->role(UserRole::from($role))->create());

        foreach (['super-admin', 'admin', 'accounts-head', 'operation-head', 'accounts', 'data-entry'] as $area) {
            $this->getJson("/api/{$area}/dashboard")->assertStatus(in_array($area, $allowed, true) ? 200 : 403);
        }
    })->with([
        // Passport entry (data-entry) is for the data entry team and its head, not admins.
        // Accounts (parties, cash) is the accounts team's: admins only approve.
        'super admin' => ['super_admin', ['super-admin', 'admin']],
        'admin' => ['admin', ['admin']],
        'accounts head' => ['accounts_head', ['accounts-head', 'accounts']],
        'operations head' => ['operation_head', ['operation-head', 'data-entry']],
        'accounts' => ['accounts', ['accounts']],
        'data entry' => ['data_entry', ['data-entry']],
    ]);

    it('gives the accounts head the read-only passport reports, not passport entry', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());

        $this->getJson('/api/reports/summary')->assertOk();
        $this->getJson('/api/reports/passports')->assertOk();
        $this->getJson('/api/data-entry/passports')->assertForbidden();
        $this->getJson('/api/admin/companies')->assertForbidden();
        $this->getJson('/api/admin/references')->assertForbidden();
        $this->getJson('/api/accounts/parties')->assertOk();
    });

    it('lists the roles each role may assign', function (string $role, array $assignable) {
        Sanctum::actingAs(User::factory()->role(UserRole::from($role))->create());

        $this->getJson('/api/roles')->assertOk()->assertJsonPath('data.*.value', $assignable);
    })->with([
        'super admin' => ['super_admin', ['admin', 'accounts_head', 'operation_head', 'accounts', 'data_entry']],
        // Users are not the admin's any more (the super admin manages them).
        'admin' => ['admin', []],
        'accounts head' => ['accounts_head', ['accounts']],
        'operations head' => ['operation_head', ['data_entry']],
        'accounts' => ['accounts', []],
        'data entry' => ['data_entry', []],
    ]);

    it('lets the accounts head manage accounts users only', function () {
        $head = User::factory()->accountsHead()->create();
        $clerk = User::factory()->accounts()->create();
        $entry = User::factory()->dataEntry()->create();
        Sanctum::actingAs($head);

        $this->getJson('/api/admin/users?per_page=50')
            ->assertOk()
            ->assertJsonPath('meta.total', 2); // the clerk and themselves
        $this->postJson('/api/admin/users', [
            'name' => 'New Clerk', 'email' => 'clerk2@afwan.test', 'role' => 'accounts',
            'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
        ])->assertCreated();
        $this->postJson('/api/admin/users', [
            'name' => 'New Entry', 'email' => 'entry2@afwan.test', 'role' => 'data_entry',
            'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
        ])->assertForbidden();
        $this->patchJson("/api/admin/users/{$clerk->id}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/admin/users/{$entry->id}", ['is_active' => false])->assertForbidden();
        $this->patchJson("/api/admin/users/{$clerk->id}", ['role' => 'accounts_head'])->assertForbidden();
    });

    it('lets the operations head manage data entry users only', function () {
        $head = User::factory()->operationHead()->create();
        $entry = User::factory()->dataEntry()->create();
        $clerk = User::factory()->accounts()->create();
        $otherHead = User::factory()->operationHead()->create();
        Sanctum::actingAs($head);

        $this->getJson('/api/admin/users?per_page=50')
            ->assertOk()
            ->assertJsonPath('meta.total', 2); // the data entry user and themselves
        $this->postJson('/api/admin/users', [
            'name' => 'New Entry', 'email' => 'entry2@afwan.test', 'role' => 'data_entry',
            'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
        ])->assertCreated();
        $this->postJson('/api/admin/users', [
            'name' => 'New Clerk', 'email' => 'clerk2@afwan.test', 'role' => 'accounts',
            'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
        ])->assertForbidden();
        $this->patchJson("/api/admin/users/{$entry->id}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/admin/users/{$clerk->id}", ['is_active' => false])->assertForbidden();
        $this->patchJson("/api/admin/users/{$otherHead->id}", ['is_active' => false])->assertForbidden();
        $this->patchJson("/api/admin/users/{$entry->id}", ['role' => 'operation_head'])->assertForbidden();
    });

    it('gives the operations head passport entry, reports, companies and references, not accounts', function () {
        Sanctum::actingAs(User::factory()->operationHead()->create());

        $this->getJson('/api/data-entry/passports')->assertOk();
        $this->getJson('/api/reports/summary')->assertOk();
        $this->getJson('/api/admin/companies')->assertOk();
        $this->getJson('/api/admin/references')->assertOk();
        $this->getJson('/api/accounts/parties')->assertForbidden();
        $this->getJson('/api/admin/countries')->assertForbidden();
    });

    it('gives every staff role the step bar (counts and step definitions) for All Passports', function (string $role) {
        Sanctum::actingAs(User::factory()->{$role}()->create());

        $this->getJson('/api/data-entry/workflow/summary')->assertOk()->assertJsonStructure(['data' => ['steps', 'step1']]);
        $this->getJson('/api/data-entry/workflow/config')->assertOk()->assertJsonStructure(['data' => ['steps']]);
    })->with(['dataEntry', 'operationHead', 'accounts', 'accountsHead', 'admin', 'superAdmin']);

    it('lets the super admin manage the heads; the admin manages no users', function () {
        $opsHead = User::factory()->operationHead()->create();
        $accountsHead = User::factory()->accountsHead()->create();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/admin/users')->assertForbidden();
        $this->patchJson("/api/admin/users/{$opsHead->id}", ['is_active' => false])->assertForbidden();
        $this->postJson("/api/admin/users/{$accountsHead->id}/reset-password", ['password' => 'new-secret-22'])->assertForbidden();
        expect($opsHead->fresh()->is_active)->toBeTrue();

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->patchJson("/api/admin/users/{$opsHead->id}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/admin/users/{$accountsHead->id}", ['is_active' => false])->assertOk();
    });
});

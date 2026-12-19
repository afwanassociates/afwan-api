<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Permissions: which role may open which page. Every page has a default (the
 * access each role had before this setting existed); the super admin can change any role's
 * access, and those changes are stored in role_permissions. The super admin is a column like
 * the others (by default the reports, not the operations pages). The Permissions page itself
 * is not one of these pages: it is always the super admin's, so nobody can lock it out.
 *
 * The server enforces it: the routes of each page use the "permission" middleware and the
 * page's policies ask allows().
 */
class Permissions
{
    /**
     * Every configurable page and action: key => [label, group, default roles, and for an
     * action its page ("parent": a page key, 'flow.steps' for every step page, or null for
     * the whole group) and the roles it can be given to ("available": the roles that reach
     * its screen; every role when missing)].
     *
     * @var array<string, array{label: string, group: string, roles: list<string>, parent?: string|null, available?: list<string>}>
     */
    public const PAGES = [
        'report.payment' => ['label' => 'Payment Report', 'group' => 'Reports', 'roles' => ['super_admin', 'admin', 'accounts_head']],
        'report.companies' => ['label' => 'Company Report', 'group' => 'Reports', 'roles' => ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry']],
        'report.references' => ['label' => 'Reference Report', 'group' => 'Reports', 'roles' => ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry']],
        'report.agents' => ['label' => 'Processing Agent Report', 'group' => 'Reports', 'roles' => ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry']],
        'report.all_passports' => ['label' => 'All Passports', 'group' => 'Reports', 'roles' => ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry']],
        'report.returned_passports' => ['label' => 'Returned Passports', 'group' => 'Reports', 'roles' => ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry']],
        'agents.approvals' => ['label' => 'Recruitment Agent Approvals', 'group' => 'Recruitment agents', 'roles' => ['operation_head']],
        'agents.changes' => ['label' => 'Recruitment Agent Changes', 'group' => 'Recruitment agents', 'roles' => ['accounts_head']],
        'agents.list' => ['label' => 'Recruitment Agents', 'group' => 'Manage', 'roles' => ['operation_head']],
        'manage.companies' => ['label' => 'Companies', 'group' => 'Manage', 'roles' => ['operation_head']],
        'manage.references' => ['label' => 'References', 'group' => 'Manage', 'roles' => ['operation_head']],
        'manage.medical_centers' => ['label' => 'Medical Centers', 'group' => 'Manage', 'roles' => ['operation_head']],

        // Actions. Passport work is on the passport team's pages: the operations head and data
        // entry only. Fixed rules stay outside: nobody decides their own entry or request, data
        // entry edits their own passports until the medical slip, nothing is ever deleted.
        'passport.edit_any' => ['label' => 'Edit any passport, at any stage', 'group' => 'Passport flow', 'parent' => 'flow.entry_list', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'passport.return' => ['label' => 'Return passports to their owners', 'group' => 'Passport flow', 'parent' => 'flow.entry_list', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'passport.undo_return' => ['label' => 'Undo a return', 'group' => 'Reports', 'parent' => 'report.returned_passports', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'medical.retest' => ['label' => 'Medical re-test, and edit anyone\'s medical', 'group' => 'Passport flow', 'parent' => 'flow.medical', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'medical.cancel_result' => ['label' => 'Cancel a medical result', 'group' => 'Passport flow', 'parent' => 'flow.medical', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'steps.undo' => ['label' => 'Undo a step (Online mark, slip, BMET, flight, Calling, Visa)', 'group' => 'Passport flow', 'parent' => 'flow.steps', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'steps.edit_any' => ['label' => 'Edit anyone\'s step record', 'group' => 'Passport flow', 'parent' => 'flow.steps', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        'agents.assign' => ['label' => 'Assign recruitment agents', 'group' => 'Passport flow', 'parent' => 'flow.entry_list', 'roles' => ['data_entry'], 'available' => self::PASSPORT_TEAM],
        'agents.request_undo' => ['label' => 'Ask to undo an approved agent', 'group' => 'Passport flow', 'parent' => 'flow.entry_list', 'roles' => ['data_entry'], 'available' => self::PASSPORT_TEAM],
        'agents.undo_approval' => ['label' => 'Undo an agent approval (passport page)', 'group' => 'Passport flow', 'parent' => 'flow.entry_list', 'roles' => ['operation_head'], 'available' => self::PASSPORT_TEAM],
        // The accounts staff's entries. An accounts head's own entries always go to the super
        // admin, and approved entries are corrected through edit requests (the super admin's).
        'accounts.approve' => ['label' => 'Approve the accounts staff\'s entries', 'group' => 'Accounts', 'parent' => 'accounts.approvals', 'roles' => ['accounts_head'], 'available' => self::ACCOUNTS_TEAM],
        'reports.export' => ['label' => 'Download CSV exports (every report and list)', 'group' => 'Reports', 'parent' => null, 'roles' => ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry']],

        // The passport flow pages (one entry per step page is added from the workflow) and
        // their buttons: the passport team.
        'flow.add_passport' => ['label' => 'Add Passport', 'group' => 'Passport flow', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],
        'flow.entry_list' => ['label' => 'Passport Entry List', 'group' => 'Passport flow', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],
        'flow.medical' => ['label' => 'Medical', 'group' => 'Passport flow', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],
        'medical.slip' => ['label' => 'Add or edit the medical slip', 'group' => 'Passport flow', 'parent' => 'flow.entry_list', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],
        'medical.result' => ['label' => 'Medical date and Fit / Unfit result', 'group' => 'Passport flow', 'parent' => 'flow.medical', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],
        'steps.mark_online' => ['label' => 'Mark Online', 'group' => 'Passport flow', 'parent' => 'flow.medical', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],
        'steps.record' => ['label' => 'Record step actions', 'group' => 'Passport flow', 'parent' => 'flow.steps', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM],

        // The accounts pages and their buttons: the accounts team (Approvals also the approvers).
        // The money summary on the dashboard (Accounts summary): read-only totals and balances.
        'accounts.summary' => ['label' => 'Accounts summary (dashboard)', 'group' => 'Accounts', 'roles' => ['super_admin', 'admin', 'accounts_head', 'accounts']],
        'accounts.parties' => ['label' => 'Party / Owner (and ledgers)', 'group' => 'Accounts', 'roles' => self::ACCOUNTS_TEAM, 'available' => self::ACCOUNTS_TEAM],
        'accounts.party_rates' => ['label' => 'Party Rates', 'group' => 'Accounts', 'roles' => ['accounts_head'], 'available' => self::ACCOUNTS_TEAM],
        'accounts.cash' => ['label' => 'Cash Management (and Expenses)', 'group' => 'Accounts', 'roles' => self::ACCOUNTS_TEAM, 'available' => self::ACCOUNTS_TEAM],
        'accounts.owner_loans' => ['label' => 'Owner loans', 'group' => 'Accounts', 'roles' => self::ACCOUNTS_TEAM, 'available' => self::ACCOUNTS_TEAM],
        // Agent Payments (read-only ledgers): also the super admin and admin.
        'accounts.agent_payments' => ['label' => 'Processing Agent Payments', 'group' => 'Accounts', 'roles' => ['super_admin', 'admin', 'accounts_head', 'accounts'], 'available' => ['super_admin', 'admin', 'accounts_head', 'accounts']],
        // Malaysia agents (user, 2026-12-13): the list (the accounts head) and what each was paid
        // (read-only, like Agent Payments).
        'accounts.bank_accounts' => ['label' => 'Bank Accounts', 'group' => 'Accounts', 'roles' => ['accounts_head'], 'available' => self::ACCOUNTS_TEAM],
        'accounts.expense_types' => ['label' => 'Expense Types', 'group' => 'Accounts', 'roles' => ['accounts_head'], 'available' => self::ACCOUNTS_TEAM],
        'accounts.malaysia_agents' => ['label' => 'Malaysia Agents', 'group' => 'Accounts', 'roles' => ['accounts_head'], 'available' => self::ACCOUNTS_TEAM],
        'accounts.malaysia_agent_payments' => ['label' => 'Malaysia Agent Payments', 'group' => 'Accounts', 'roles' => ['super_admin', 'admin', 'accounts_head', 'accounts'], 'available' => ['super_admin', 'admin', 'accounts_head', 'accounts']],
        'accounts.approvals' => ['label' => 'Approvals / My entries', 'group' => 'Accounts', 'roles' => ['super_admin', 'admin', 'accounts_head', 'accounts'], 'available' => ['super_admin', 'admin', 'accounts_head', 'accounts']],
        'accounts.prepare' => ['label' => 'Prepare entries (receive, payment, transfer, party lines, loan bills)', 'group' => 'Accounts', 'parent' => 'accounts.cash', 'roles' => self::ACCOUNTS_TEAM, 'available' => self::ACCOUNTS_TEAM],
        'accounts.set_prices' => ['label' => 'Set passport prices (standard and party rates)', 'group' => 'Accounts', 'parent' => 'accounts.party_rates', 'roles' => ['accounts_head'], 'available' => self::ACCOUNTS_TEAM],
    ];

    /** The accounts team: the only roles that reach the accounts pages. */
    private const ACCOUNTS_TEAM = ['accounts_head', 'accounts'];

    /** The actions under their page, in working order. */
    private const ACTION_ORDER = [
        'passport.undo_return', 'reports.export',
        'medical.slip', 'agents.assign', 'agents.request_undo', 'agents.undo_approval', 'passport.return', 'passport.edit_any',
        'medical.result', 'steps.mark_online', 'medical.retest', 'medical.cancel_result',
        'steps.record', 'steps.edit_any', 'steps.undo',
        'accounts.set_prices', 'accounts.prepare', 'accounts.approve',
    ];

    /** The groups of the Permissions page, in order. */
    private const GROUPS = ['Reports', 'Passport flow', 'Recruitment agents', 'Manage', 'Accounts'];

    /** The passport team: the only roles that reach the passport pages and their actions. */
    private const PASSPORT_TEAM = ['operation_head', 'data_entry'];

    /** The roles the super admin can configure (the super admin too). */
    public const ROLES = ['super_admin', 'admin', 'operation_head', 'accounts_head', 'accounts', 'data_entry'];

    /**
     * Every page and action, in the order of the Permissions page: by group (Reports, Passport
     * flow, Recruitment agents, Manage, Accounts), each page followed by its own actions; the
     * step pages (flow.step.<key>, from the workflow) after Medical, then the actions of every
     * step page; a group's own actions (no page) last. Each entry has "kind" (page or action).
     *
     * @return array<string, array{label: string, group: string, roles: list<string>, kind: string, parent?: string|null, available?: list<string>}>
     */
    public static function all(): array
    {
        $request = app()->bound('request') ? request() : null;
        if ($request?->attributes->has('permissions.all')) {
            return $request->attributes->get('permissions.all');
        }

        $pages = [];
        $actions = [];
        foreach (self::PAGES as $key => $entry) {
            if (array_key_exists('parent', $entry)) {
                $actions[$entry['parent'] ?? '_group:'.$entry['group']][$key] = [...$entry, 'kind' => 'action'];
            } else {
                $pages[$key] = [...$entry, 'kind' => 'page'];
            }
        }
        // Under each page, the actions in working order.
        foreach ($actions as $parent => $list) {
            uksort($list, fn (string $a, string $b) => array_search($a, self::ACTION_ORDER, true) <=> array_search($b, self::ACTION_ORDER, true));
            $actions[$parent] = $list;
        }
        $steps = [];
        foreach (app(Workflow::class)->recordStepLabels() as $step => $label) {
            $steps["flow.step.{$step}"] = ['label' => $label, 'group' => 'Passport flow', 'roles' => self::PASSPORT_TEAM, 'available' => self::PASSPORT_TEAM, 'kind' => 'page'];
        }

        $all = [];
        foreach (self::GROUPS as $group) {
            foreach ($pages as $key => $page) {
                if ($page['group'] !== $group) {
                    continue;
                }
                $all[$key] = $page;
                $all += $actions[$key] ?? [];
                if ($key === 'flow.medical') {
                    $all += $steps;
                    $all += $actions['flow.steps'] ?? [];
                }
            }
            $all += $actions['_group:'.$group] ?? [];
        }
        $request?->attributes->set('permissions.all', $all);

        return $all;
    }

    /** Request attribute holding the stored changes, loaded once per request. */
    private const CACHE = 'permissions.overrides';

    /**
     * Whether the user (or role) may open the page.
     */
    public static function allows(User|UserRole $who, string $key): bool
    {
        $role = $who instanceof User ? $who->role : $who;

        if (! isset(self::all()[$key]) || ! self::available($role->value, $key)) {
            return false;
        }

        return self::overrides()[$role->value][$key] ?? in_array($role->value, self::all()[$key]['roles'], true);
    }

    /**
     * Whether the role can be given the page or action at all (it reaches its screen).
     */
    public static function available(string $role, string $key): bool
    {
        return in_array($role, self::all()[$key]['available'] ?? self::ROLES, true);
    }

    /**
     * A passport-team page's data (Passport Entry List, Medical, a step page): 403 when the
     * passport team member may not open it. Other roles keep their read-only access.
     */
    public static function authorizeTeamPage(?User $user, string $key): void
    {
        if ($user === null || ! $user->hasRole(UserRole::DataEntry, UserRole::OperationHead)) {
            return;
        }
        abort_unless(self::allows($user, $key), 403, 'You do not have permission to open this page.');
    }

    /**
     * A CSV download (Settings → Permissions: Download CSV exports): 403 when not allowed.
     */
    public static function authorizeExport(?User $user): void
    {
        abort_unless($user !== null && self::allows($user, 'reports.export'), 403, 'You may not download CSV exports.');
    }

    /**
     * Whether the user may open at least one of the pages.
     *
     * @param  list<string>  $keys
     */
    public static function allowsAny(User|UserRole $who, array $keys): bool
    {
        foreach ($keys as $key) {
            if (self::allows($who, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pages the user may open (for the web app's menu and page guards).
     *
     * @return list<string>
     */
    public static function forUser(User $user): array
    {
        return array_values(array_filter(array_keys(self::all()), fn (string $key) => self::allows($user, $key)));
    }

    /**
     * The Permissions page: every page with each role's access and whether it is the default.
     *
     * @return list<array<string, mixed>>
     */
    public static function matrix(): array
    {
        $rows = [];
        foreach (self::all() as $key => $page) {
            $roles = [];
            foreach (self::ROLES as $role) {
                $default = in_array($role, $page['roles'], true);
                $allowed = self::allows(UserRole::from($role), $key);
                $roles[$role] = ['allowed' => $allowed, 'default' => $default, 'available' => self::available($role, $key)];
            }
            $rows[] = ['key' => $key, 'label' => $page['label'], 'group' => $page['group'], 'kind' => $page['kind'], 'parent' => $page['parent'] ?? null, 'roles' => $roles];
        }

        return $rows;
    }

    /**
     * Save the super admin's changes: role => [permission => allowed]. A value equal to the
     * default removes the stored row (back to the default). Every change is logged.
     *
     * @param  array<string, array<string, bool>>  $changes
     */
    public static function save(array $changes, User $actor): void
    {
        DB::transaction(function () use ($changes, $actor) {
            foreach ($changes as $role => $permissions) {
                foreach ($permissions as $key => $allowed) {
                    $default = in_array($role, self::all()[$key]['roles'], true);
                    if (self::allows(UserRole::from($role), $key) === $allowed) {
                        continue;
                    }

                    if ($allowed === $default) {
                        DB::table('role_permissions')->where(['role' => $role, 'permission' => $key])->delete();
                    } else {
                        DB::table('role_permissions')->updateOrInsert(
                            ['role' => $role, 'permission' => $key],
                            ['allowed' => $allowed, 'updated_by' => $actor->id, 'updated_at' => now(), 'created_at' => now()],
                        );
                    }
                    DB::table('permission_changes')->insert(['role' => $role, 'permission' => $key, 'allowed' => $allowed, 'user_id' => $actor->id, 'created_at' => now()]);
                }
            }
        });
        self::flush();
    }

    /**
     * Back to the defaults for every role (logged).
     */
    public static function reset(User $actor): void
    {
        DB::transaction(function () use ($actor) {
            foreach (DB::table('role_permissions')->get(['role', 'permission']) as $row) {
                DB::table('permission_changes')->insert(['role' => $row->role, 'permission' => $row->permission, 'allowed' => null, 'user_id' => $actor->id, 'created_at' => now()]);
            }
            DB::table('role_permissions')->delete();
        });
        self::flush();
    }

    /** Forget the loaded changes (after saving). */
    public static function flush(): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove(self::CACHE);
        }
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private static function overrides(): array
    {
        // Loaded once per request and kept on the request, never longer: a long-running
        // server must see a change on the next request.
        $request = app()->bound('request') ? request() : null;
        if ($request?->attributes->has(self::CACHE)) {
            return $request->attributes->get(self::CACHE);
        }

        $overrides = [];
        try {
            foreach (DB::table('role_permissions')->get(['role', 'permission', 'allowed']) as $row) {
                $overrides[$row->role][$row->permission] = (bool) $row->allowed;
            }
        } catch (QueryException) {
            // Deployed before its migration ran (no role_permissions table yet): everyone keeps
            // the default access, the site keeps working. Run the migration to save changes.
            $overrides = [];
        }
        $request?->attributes->set(self::CACHE, $overrides);

        return $overrides;
    }
}

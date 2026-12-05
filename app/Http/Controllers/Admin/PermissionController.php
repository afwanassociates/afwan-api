<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Permissions (the super admin only): which role may open which page.
 */
class PermissionController extends Controller
{
    /**
     * Every page with each role's access, and the latest changes.
     */
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'roles' => array_map(fn (string $role) => ['value' => $role, 'label' => UserRole::from($role)->label()], Permissions::ROLES),
            'pages' => Permissions::matrix(),
            'changes' => DB::table('permission_changes')
                ->leftJoin('users', 'users.id', '=', 'permission_changes.user_id')
                ->orderByDesc('permission_changes.id')
                ->limit(20)
                ->get(['permission_changes.role', 'permission_changes.permission', 'permission_changes.allowed', 'users.name as user', 'permission_changes.created_at'])
                ->map(fn ($row) => [
                    'role' => $row->role,
                    'permission' => $row->permission,
                    'label' => Permissions::all()[$row->permission]['label'] ?? $row->permission,
                    'allowed' => $row->allowed === null ? null : (bool) $row->allowed,
                    'user' => $row->user,
                    'created_at' => $row->created_at,
                ]),
        ]]);
    }

    /**
     * Save changes: { changes: { role: { page: true|false } } }.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'changes' => ['required', 'array'],
            'changes.*' => ['array'],
            'changes.*.*' => ['boolean'],
        ]);

        foreach ($data['changes'] as $role => $pages) {
            if (! in_array($role, Permissions::ROLES, true)) {
                abort(422, "Unknown role: {$role}.");
            }
            foreach ($pages as $key => $allowed) {
                if (! isset(Permissions::all()[$key])) {
                    abort(422, "Unknown page: {$key}.");
                }
                if ($allowed && ! Permissions::available($role, $key)) {
                    abort(422, Permissions::all()[$key]['label'].' cannot be given to this role: it does not reach that screen.');
                }
            }
        }

        Permissions::save($data['changes'], $request->user());

        return $this->show();
    }

    /**
     * Every role back to its default access.
     */
    public function reset(Request $request): JsonResponse
    {
        Permissions::reset($request->user());

        return $this->show();
    }
}

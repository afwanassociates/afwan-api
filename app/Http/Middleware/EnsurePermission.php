<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * permission:key1,key2 — the signed-in, active user may open at least one of these pages
 * (Settings → Permissions).
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }
        if (! $user->is_active) {
            abort(403, 'Your account has been deactivated.');
        }
        if (! Permissions::allowsAny($user, $keys)) {
            abort(403, 'You do not have permission to open this page.');
        }

        return $next($request);
    }
}

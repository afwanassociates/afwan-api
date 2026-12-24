<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangeOwnPasswordRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PasswordController extends Controller
{
    /**
     * The signed-in user changes their own password. This session stays signed in; every
     * other session and API token of the user is signed out.
     */
    public function update(ChangeOwnPasswordRequest $request): Response
    {
        $user = $request->user();
        $user->password = $request->validated('password');
        $user->forceFill(['remember_token' => Str::random(60)])->save();

        $current = $request->hasSession() ? $request->session()->getId() : null;
        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($current, fn ($query, string $id) => $query->where('id', '<>', $id))
            ->delete();
        $user->tokens()->delete();

        return response()->noContent();
    }
}

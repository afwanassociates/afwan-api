<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\PartyType;
use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Support\PartyBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /accounts/parties/{party}/balance — a party's balance for the refund form (user,
 * 2026-12-31): received, refunded, charged, balance and what can be refunded now.
 * except_payment_id leaves out the refund being edited.
 */
class PartyBalanceController extends Controller
{
    public function __invoke(Request $request, Party $party): JsonResponse
    {
        Gate::authorize('view', $party);
        abort_unless($party->type === PartyType::Client, 404);
        $except = $request->validate(['except_payment_id' => ['nullable', 'integer']])['except_payment_id'] ?? null;
        $balance = PartyBalance::of([$party->id], $except === null ? null : (int) $except)[$party->id];

        return response()->json(['data' => [...$balance, 'refundable' => max(0.0, $balance['balance'])]]);
    }
}

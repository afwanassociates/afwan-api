<?php

namespace App\Support;

use App\Enums\ApprovalStatus;
use App\Models\PassportEntry;
use Illuminate\Support\Facades\DB;

/**
 * What a passport costs and what was paid toward it (user, 2026-12-10).
 *
 * Paid (net): the reference's money that pays for it, step by step (App\Support\ReferenceMoney,
 * user 2026-12-19): receipts (approved or waiting) and moves, less refunds.
 *
 * Cost: its price; a returned passport costs its return charge (0 when none); either with its
 * medical slip charge on top (user, 2026-12-31). Balance = cost -
 * paid (negative: paid more, e.g. a returned passport's money to refund or move).
 *
 * Owed now (step payments, App\Support\StepCharges): what its done steps cost. Due now = owed
 * now - paid; nothing more is received.
 */
class PassportMoney
{
    /** What the passport costs (null: no price set). */
    public static function cost(PassportEntry $passport): ?float
    {
        $slip = StepCharges::slipOf($passport);
        if ($passport->current_return_id !== null) {
            return round((float) ($passport->return_charge ?? 0) + $slip, 2);
        }

        return $passport->price !== null ? round((float) $passport->price + $slip, 2) : null;
    }

    /**
     * Paid (net) per passport.
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    public static function paidOf(array $ids, ?int $exceptReceiptId = null, ?int $exceptPaymentId = null): array
    {
        if ($ids === []) {
            return [];
        }
        $parties = PassportEntry::withTrashed()->whereIn('id', $ids)->whereNotNull('reference_id')
            ->distinct()->pluck('reference_id')->map(fn ($id) => (int) $id)->values()->all();
        $paid = ReferenceMoney::of($parties, $exceptReceiptId, $exceptPaymentId)->all;

        return collect($ids)->mapWithKeys(fn (int $id) => [$id => round((float) ($paid[$id] ?? 0), 2)])->all();
    }

    /**
     * Cost - paid per passport (negative: paid more); null when it has no price.
     *
     * @param  list<int>  $ids
     * @return array<int, float|null>
     */
    public static function balances(array $ids, ?int $exceptReceiptId = null, ?int $exceptPaymentId = null): array
    {
        if ($ids === []) {
            return [];
        }
        $paid = self::paidOf($ids, $exceptReceiptId, $exceptPaymentId);

        return PassportEntry::withTrashed()->whereIn('id', $ids)
            ->get(['id', 'price', 'current_return_id', 'return_charge', 'slip_charge'])
            ->mapWithKeys(function (PassportEntry $p) use ($paid) {
                $cost = self::cost($p);

                return [$p->id => $cost === null ? null : round($cost - ($paid[$p->id] ?? 0), 2)];
            })->all();
    }

    /**
     * Owed now - paid per passport (negative: paid ahead or more); null when it has no price.
     *
     * @param  list<int>  $ids
     * @return array<int, float|null>
     */
    public static function duesNow(array $ids, ?int $exceptReceiptId = null): array
    {
        if ($ids === []) {
            return [];
        }
        $paid = self::paidOf($ids, $exceptReceiptId);
        $steps = app(StepCharges::class);

        return PassportEntry::withTrashed()->whereIn('id', $ids)
            ->get(['id', 'price', 'reference_id', 'company_id', 'current_stage', 'stage_status', 'current_return_id', 'return_charge', 'slip_charge'])
            ->mapWithKeys(function (PassportEntry $p) use ($paid, $steps) {
                $owed = $steps->dueCost($p);

                return [$p->id => $owed === null ? null : round($owed - ($paid[$p->id] ?? 0), 2)];
            })->all();
    }

    /**
     * Refunded per passport (refunds not cancelled).
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    public static function refundedOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('cash_payment_passports as cpp')
            ->join('cash_payments as cp', 'cp.id', '=', 'cpp.cash_payment_id')
            ->where('cp.status', '!=', ApprovalStatus::Cancelled->value)
            ->whereIn('cpp.passport_entry_id', $ids)
            ->groupBy('cpp.passport_entry_id')
            ->selectRaw('cpp.passport_entry_id, sum(cpp.amount) as refunded')
            ->pluck('refunded', 'passport_entry_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }

    /**
     * Approved moves per passport (net: in minus out).
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    public static function movedOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('payment_move_lines as pml')
            ->join('payment_moves as pm', 'pm.id', '=', 'pml.payment_move_id')
            ->where('pm.status', ApprovalStatus::Approved->value)
            ->whereIn('pml.passport_entry_id', $ids)
            ->groupBy('pml.passport_entry_id')
            ->selectRaw('pml.passport_entry_id, sum(pml.amount) as moved')
            ->pluck('moved', 'passport_entry_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }
}

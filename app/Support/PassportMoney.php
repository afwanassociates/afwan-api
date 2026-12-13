<?php

namespace App\Support;

use App\Enums\ApprovalStatus;
use App\Models\PassportEntry;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What a passport costs and what was paid toward it (user, 2026-12-10).
 *
 * Paid (net) = its shares of receipts (approved or waiting, as before)
 *            + approved payment moves (money moved in, minus money moved out)
 *            - refunds paid back for it (any refund not cancelled).
 *
 * Cost: its price; a returned passport costs its return charge (0 when none). Balance = cost -
 * paid (negative: paid more, e.g. a returned passport's money to refund or move).
 *
 * Owed now (step payments, App\Support\StepCharges): what its done steps cost. Due now = owed
 * now - paid; nothing more is received.
 */
class PassportMoney
{
    /**
     * Every amount toward a passport, one row each (passport_entry_id, amount): receipt
     * shares, approved moves and refunds (negative). $exceptReceiptId leaves out the receipt
     * being edited, $exceptPaymentId the refund being edited.
     */
    public static function rows(?int $exceptReceiptId = null, ?int $exceptPaymentId = null): QueryBuilder
    {
        $receipts = DB::table('cash_receipt_passports')
            ->when($exceptReceiptId, fn (QueryBuilder $q, int $id) => $q->where('cash_receipt_id', '!=', $id))
            ->select('passport_entry_id', 'amount');
        $moves = DB::table('payment_move_lines as pml')
            ->join('payment_moves as pm', 'pm.id', '=', 'pml.payment_move_id')
            ->where('pm.status', ApprovalStatus::Approved->value)
            ->select('pml.passport_entry_id', 'pml.amount');
        $refunds = DB::table('cash_payment_passports as cpp')
            ->join('cash_payments as cp', 'cp.id', '=', 'cpp.cash_payment_id')
            ->where('cp.status', '!=', ApprovalStatus::Cancelled->value)
            ->when($exceptPaymentId, fn (QueryBuilder $q, int $id) => $q->where('cpp.cash_payment_id', '!=', $id))
            ->selectRaw('cpp.passport_entry_id, -cpp.amount as amount');

        return $receipts->unionAll($moves)->unionAll($refunds);
    }

    /**
     * Per passport: paid (net). Filter it with crp.passport_entry_id.
     */
    public static function paid(?int $exceptReceiptId = null, ?int $exceptPaymentId = null): QueryBuilder
    {
        return DB::query()
            ->fromSub(self::rows($exceptReceiptId, $exceptPaymentId), 'crp')
            ->selectRaw('crp.passport_entry_id, sum(crp.amount) as paid')
            ->groupBy('crp.passport_entry_id');
    }

    /**
     * Paid (net) of the passport whose id is $id (a column), as one SQL value.
     */
    public static function paidSql(string $id): string
    {
        $approved = ApprovalStatus::Approved->value;
        $cancelled = ApprovalStatus::Cancelled->value;

        return '(coalesce((select sum(x.amount) from cash_receipt_passports x where x.passport_entry_id = '.$id.'), 0)'
            .' + coalesce((select sum(ml.amount) from payment_move_lines ml join payment_moves mm on mm.id = ml.payment_move_id'
            ." where ml.passport_entry_id = {$id} and mm.status = '{$approved}'), 0)"
            .' - coalesce((select sum(rp.amount) from cash_payment_passports rp join cash_payments rc on rc.id = rp.cash_payment_id'
            ." where rp.passport_entry_id = {$id} and rc.status <> '{$cancelled}'), 0))";
    }

    /**
     * What the passport costs in SQL (null: no price). $table is passport_entries or its alias.
     */
    public static function costSql(string $table = 'passport_entries'): string
    {
        return "(case when {$table}.current_return_id is not null then coalesce({$table}.return_charge, 0) else {$table}.price end)";
    }

    /** What the passport costs (null: no price set). */
    public static function cost(PassportEntry $passport): ?float
    {
        if ($passport->current_return_id !== null) {
            return (float) ($passport->return_charge ?? 0);
        }

        return $passport->price !== null ? (float) $passport->price : null;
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
        $paid = self::paid($exceptReceiptId, $exceptPaymentId)->whereIn('crp.passport_entry_id', $ids)->pluck('paid', 'passport_entry_id');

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
            ->get(['id', 'price', 'current_return_id', 'return_charge'])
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
            ->get(['id', 'price', 'reference_id', 'company_id', 'current_stage', 'stage_status', 'current_return_id', 'return_charge'])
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

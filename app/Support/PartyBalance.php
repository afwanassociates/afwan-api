<?php

namespace App\Support;

use App\Enums\ApprovalStatus;
use App\Enums\BusinessType;
use App\Enums\CashPaymentType;
use App\Enums\PartyTransactionType;
use Illuminate\Support\Facades\DB;

/**
 * A party's (reference's) balance with us (user, 2026-12-31): what it paid, what we paid back,
 * what its passports cost now, and what is left.
 *
 *   balance = received (approved) − refunded − charged − other charges
 *
 * Above 0 it is the party's money with us (its advance, the most that can be refunded); below 0
 * it is what the party owes. The same pot as App\Support\ReferenceMoney: receipts waiting for
 * approval do not count (shown apart), refunds count from when they are entered (the money is
 * spoken for), cancelled ones never. Shown on the refund form, the Reference Payment Report and
 * the Passport Step Payment report, so all three agree. Other charges are the receivables entered
 * by hand on the party's ledger (Add receivable), once approved, as the ledger counts them.
 */
class PartyBalance
{
    /**
     * @param  list<int>  $partyIds
     * @return array<int, array{received: float, waiting: float, refunded: float, charged: float, other: float, balance: float}>
     */
    public static function of(array $partyIds, ?int $exceptPaymentId = null): array
    {
        $partyIds = array_values(array_unique(array_map('intval', $partyIds)));
        if ($partyIds === []) {
            return [];
        }
        $receipts = DB::table('cash_receipts')
            ->whereIn('party_id', $partyIds)
            ->where('business_type', BusinessType::Recruitment->value)
            ->where('status', '!=', ApprovalStatus::Cancelled->value)
            ->selectRaw('party_id, status, sum(amount) as total')
            ->groupBy('party_id', 'status')
            ->get();
        $refunds = DB::table('cash_payments')
            ->whereIn('party_id', $partyIds)
            ->where('payment_type', CashPaymentType::Refund->value)
            ->where('status', '!=', ApprovalStatus::Cancelled->value)
            ->when($exceptPaymentId, fn ($q, int $id) => $q->where('id', '!=', $id))
            ->selectRaw('party_id, sum(amount) as total')
            ->groupBy('party_id')
            ->pluck('total', 'party_id');
        $charged = ReferenceMoney::charged($partyIds);
        // Hand-entered receivables: no receipt, payment, loan bill or passport behind them.
        $other = DB::table('party_transactions')
            ->whereIn('party_id', $partyIds)
            ->where('type', PartyTransactionType::Receivable->value)
            ->where('status', ApprovalStatus::Approved->value)
            ->whereNull('cash_receipt_id')->whereNull('cash_payment_id')
            ->whereNull('owner_loan_bill_id')->whereNull('passport_entry_id')
            ->selectRaw('party_id, sum(amount) as total')
            ->groupBy('party_id')
            ->pluck('total', 'party_id');

        $result = [];
        foreach ($partyIds as $id) {
            $mine = $receipts->where('party_id', $id);
            $received = (float) $mine->where('status', ApprovalStatus::Approved->value)->sum('total');
            $waiting = (float) $mine->where('status', '!=', ApprovalStatus::Approved->value)->sum('total');
            $refunded = (float) ($refunds[$id] ?? 0);
            $cost = (float) ($charged[$id] ?? 0);
            $extra = (float) ($other[$id] ?? 0);
            $result[$id] = [
                'received' => round($received, 2),
                'waiting' => round($waiting, 2),
                'refunded' => round($refunded, 2),
                'charged' => round($cost, 2),
                'other' => round($extra, 2),
                'balance' => round($received - $refunded - $cost - $extra, 2),
            ];
        }

        return $result;
    }

    /** The most that can be refunded to the party now (its advance, never below 0). */
    public static function refundable(int $partyId, ?int $exceptPaymentId = null): float
    {
        return max(0.0, self::of([$partyId], $exceptPaymentId)[$partyId]['balance']);
    }
}

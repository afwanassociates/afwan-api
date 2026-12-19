<?php

namespace App\Support;

use App\Models\Company;
use App\Models\PartyCompanyRate;
use App\Models\PassportEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Passport prices for the payment report. A passport's price is locked when it
 * is entered, or when its reference or company changes: the reference's rate
 * for the company, else the company's standard rate, else none. Special
 * prices on one passport were removed (user, 2026-12-05): no new ones are set;
 * an old one keeps its price until a rate is saved with $updateExisting.
 *
 * Saving a rate fills the passports of that scope that have no price yet;
 * with $updateExisting, it also changes the ones priced before.
 */
class PassportPricing
{
    public const COMPANY = 'company';

    public const REFERENCE = 'reference';

    /** An old special price on one passport (no new ones are set). */
    public const SPECIAL = 'special';

    /**
     * The current rate for a reference's passports of a company.
     *
     * @return array{0: string|null, 1: string|null} [price, source]
     */
    public static function rateFor(?int $referenceId, ?int $companyId): array
    {
        if ($companyId === null) {
            return [null, null];
        }
        if ($referenceId !== null) {
            $own = PartyCompanyRate::query()->where('party_id', $referenceId)->where('company_id', $companyId)->value('rate');
            if ($own !== null) {
                return [(string) $own, self::REFERENCE];
            }
        }
        $standard = Company::withTrashed()->whereKey($companyId)->value('rate');

        return $standard !== null ? [(string) $standard, self::COMPANY] : [null, null];
    }

    /** Lock the price of a new passport, or of one whose reference or company changed. */
    public static function lock(PassportEntry $passport): void
    {
        if ($passport->exists && ! $passport->isDirty(['reference_id', 'company_id'])) {
            return;
        }
        // A cleared passport keeps the price its clearance settled.
        if ($passport->exists && $passport->clearance_id !== null) {
            return;
        }
        [$passport->price, $passport->price_source] = self::rateFor($passport->reference_id, $passport->company_id);
    }

    /**
     * Set (or, with null, remove) a company's standard rate.
     *
     * @return array{filled: int, updated: int, kept: int}
     */
    public static function setCompanyRate(Company $company, ?float $rate, bool $updateExisting): array
    {
        $company->forceFill(['rate' => $rate])->save();

        // Passports of references with their own rate for this company keep it.
        return self::apply(PassportEntry::query()
            ->where('company_id', $company->id)
            ->whereNotIn('reference_id', PartyCompanyRate::query()->where('company_id', $company->id)->select('party_id')), $updateExisting);
    }

    /**
     * Set (or, with null, remove) a reference's own rate for a company.
     *
     * @return array{filled: int, updated: int, kept: int}
     */
    public static function setReferenceRate(int $referenceId, int $companyId, ?float $rate, bool $updateExisting): array
    {
        if ($rate === null) {
            PartyCompanyRate::query()->where('party_id', $referenceId)->where('company_id', $companyId)->delete();
        } else {
            PartyCompanyRate::query()->updateOrCreate(['party_id' => $referenceId, 'company_id' => $companyId], ['rate' => $rate]);
        }

        return self::apply(PassportEntry::query()
            ->where('company_id', $companyId)
            ->where('reference_id', $referenceId), $updateExisting);
    }

    /**
     * Re-price the passports of a scope from the current rates (special prices
     * stay): those without a price always, the others only with $updateExisting.
     *
     * @param  Builder<PassportEntry>  $scope
     * @return array{filled: int, updated: int, kept: int}
     */
    private static function apply(Builder $scope, bool $updateExisting): array
    {
        $result = ['filled' => 0, 'updated' => 0, 'kept' => 0];

        // A cleared passport keeps its price (its clearance says it is fully paid).
        $scope->whereNull('clearance_id')->get(['id', 'entry_no', 'passport_name', 'reference_id', 'company_id', 'price', 'price_source', 'current_return_id', 'deleted_at'])
            ->each(function (PassportEntry $passport) use ($updateExisting, &$result) {
                [$price, $source] = self::rateFor($passport->reference_id, $passport->company_id);
                $unpriced = $passport->price === null;
                if (! $unpriced && ! $updateExisting) {
                    if ((string) $passport->price !== (string) $price) {
                        $result['kept']++;
                    }

                    return;
                }
                if ((string) $passport->price === (string) $price && $passport->price_source === $source) {
                    return;
                }
                $passport->forceFill(['price' => $price, 'price_source' => $source])->saveQuietly();
                PassportLedger::sync($passport);
                $result[$unpriced ? 'filled' : 'updated']++;
            });

        return $result;
    }

    /** Per receipt line: how many passports, their prices' sum and how many have none. */
    public static function lineStats(): QueryBuilder
    {
        return DB::table('cash_receipt_passports as x')
            ->join('passport_entries as xp', 'xp.id', '=', 'x.passport_entry_id')
            ->selectRaw('x.cash_receipt_line_id, count(*) as n, sum(xp.price) as price_sum, sum(case when xp.price is null then 1 else 0 end) as unpriced')
            ->groupBy('x.cash_receipt_line_id');
    }

    /**
     * What a receipt naming passports may still put on each (leaving out $exceptReceiptId): what
     * is left of its whole price, or of its return charge. Money over what it owes now pays the
     * reference's other passports (App\Support\ReferenceMoney). Null without a price (no limit).
     *
     * @param  list<int>  $ids
     * @return array<int, float|null>
     */
    public static function dues(array $ids, ?int $exceptReceiptId = null): array
    {
        $dues = collect(PassportMoney::balances($ids, $exceptReceiptId))
            ->map(fn (?float $due) => $due === null ? null : max(0.0, $due));

        // The receipt being edited may keep what it already names for a passport.
        if ($exceptReceiptId !== null) {
            $own = DB::table('cash_receipt_passports')->where('cash_receipt_id', $exceptReceiptId)
                ->whereIn('passport_entry_id', $ids)
                ->pluck('amount', 'passport_entry_id');
            foreach ($own as $id => $amount) {
                if ($dues->has($id) && $dues[$id] !== null) {
                    $dues[$id] = max((float) $dues[$id], round((float) $amount, 2));
                }
            }
        }

        return $dues->all();
    }

    /**
     * A company line's amount over its passports, in order: each one up to what is left on it,
     * then the next (no equal split: user, 2026-12-19). One without a price has no limit.
     *
     * @param  array<int, float|null>  $dues  passport id => due
     * @return array<int, float> passport id => share
     */
    public static function fill(float $amount, array $dues): array
    {
        $left = (int) round($amount * 100);
        $shares = [];
        ksort($dues);
        foreach ($dues as $id => $due) {
            $cents = $due === null ? $left : min($left, (int) round($due * 100));
            $shares[$id] = (float) ($cents / 100);
            $left -= $cents;
        }

        return $shares;
    }

    /**
     * Rows without a kept share (from a backup made before shares were kept): the share they
     * showed then, by price when every passport on the line has one, else evenly; in cents,
     * the last passport taking the rounding. Returns how many lines were filled.
     */
    public static function fillMissingShares(): int
    {
        $lines = DB::table('cash_receipt_passports')->whereNull('amount')->distinct()->pluck('cash_receipt_line_id');
        foreach ($lines as $lineId) {
            $amount = (float) DB::table('cash_receipt_lines')->where('id', $lineId)->value('amount');
            $rows = DB::table('cash_receipt_passports as crp')
                ->join('passport_entries as pe', 'pe.id', '=', 'crp.passport_entry_id')
                ->where('crp.cash_receipt_line_id', $lineId)
                ->orderBy('crp.id')
                ->get(['crp.id', 'pe.price']);
            $total = (int) round($amount * 100);
            $priceSum = $rows->sum(fn (object $r) => (float) $r->price);
            $byPrice = $rows->every(fn (object $r) => $r->price !== null) && $priceSum > 0;
            $left = $total;
            foreach ($rows->values() as $i => $row) {
                $cents = $i === $rows->count() - 1
                    ? $left
                    : (int) round($byPrice ? $total * (float) $row->price / $priceSum : $total / $rows->count());
                $left -= $cents;
                DB::table('cash_receipt_passports')->where('id', $row->id)->update(['amount' => $cents / 100]);
            }
        }

        return $lines->count();
    }
}

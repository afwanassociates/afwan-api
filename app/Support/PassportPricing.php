<?php

namespace App\Support;

use App\Models\Company;
use App\Models\PartyCompanyRate;
use App\Models\PassportEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Passport prices for the payment report. A passport's price is locked when it
 * is entered, or when its reference or company changes: the reference's rate
 * for the company, else the company's standard rate, else none. The accounts
 * head may set a special price on one passport instead.
 *
 * Saving a rate fills the passports of that scope that have no price yet;
 * with $updateExisting, it also changes the ones priced from a rate before
 * (never a special price).
 */
class PassportPricing
{
    public const COMPANY = 'company';

    public const REFERENCE = 'reference';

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

    /** Set a special price on one passport; null goes back to the current rate. */
    public static function setSpecial(PassportEntry $passport, ?float $price): void
    {
        [$passport->price, $passport->price_source] = $price === null
            ? self::rateFor($passport->reference_id, $passport->company_id)
            : [(string) $price, self::SPECIAL];
        $passport->saveQuietly();
        PassportLedger::sync($passport);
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

        $scope->where(fn (Builder $q) => $q->whereNull('price_source')->orWhere('price_source', '!=', self::SPECIAL))
            ->get(['id', 'entry_no', 'passport_name', 'reference_id', 'company_id', 'price', 'price_source', 'current_return_id', 'deleted_at'])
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
     * Per passport: what every receipt line paid toward it (its kept share), approved or not.
     * $exceptReceiptId leaves out the receipt being edited.
     */
    public static function shares(?int $exceptReceiptId = null): QueryBuilder
    {
        return DB::table('cash_receipt_passports as crp')
            ->when($exceptReceiptId, fn (QueryBuilder $q, int $id) => $q->where('crp.cash_receipt_id', '!=', $id))
            ->selectRaw('crp.passport_entry_id, sum(crp.amount) as paid')
            ->groupBy('crp.passport_entry_id');
    }

    /**
     * What is left to pay on each passport, leaving out $exceptReceiptId: price minus what
     * other receipts paid. Null for a passport without a price (no limit).
     *
     * @param  list<int>  $ids
     * @return array<int, float|null>
     */
    public static function dues(array $ids, ?int $exceptReceiptId = null): array
    {
        if ($ids === []) {
            return [];
        }
        $paid = self::shares($exceptReceiptId)->whereIn('crp.passport_entry_id', $ids)->pluck('paid', 'passport_entry_id');

        return PassportEntry::withTrashed()->whereIn('id', $ids)->pluck('price', 'id')
            ->map(fn ($price, $id) => $price === null ? null : max(0.0, round((float) $price - (float) ($paid[$id] ?? 0), 2)))
            ->all();
    }

    /**
     * A company line's amount over its passports (user, 2026-12-05): equally, but no passport
     * gets more than its due; what it cannot take goes equally to the others. In cents; the
     * rounding goes to the passports with the most left to pay. A passport without a price
     * (due null) has no limit. Anything over every due stays unassigned (refused when saving).
     *
     * @param  array<int, float|null>  $dues  passport id => due
     * @return array<int, float> passport id => share
     */
    public static function split(float $amount, array $dues): array
    {
        $left = (int) round($amount * 100);
        // Smallest due first: the capped ones are settled before the others share the rest.
        $order = array_keys($dues);
        usort($order, fn (int $a, int $b) => ($dues[$a] ?? INF) <=> ($dues[$b] ?? INF) ?: $a <=> $b);

        $shares = [];
        $count = count($order);
        foreach ($order as $i => $id) {
            $even = intdiv($left, $count - $i);
            $cap = $dues[$id] === null ? PHP_INT_MAX : (int) round($dues[$id] * 100);
            $cents = $i === $count - 1 ? min($left, $cap) : min($even, $cap);
            $shares[$id] = $cents;
            $left -= $cents;
        }
        // Cents left by intdiv: one each to the passports with room, largest due first.
        foreach (array_reverse($order) as $id) {
            if ($left <= 0) {
                break;
            }
            $cap = $dues[$id] === null ? PHP_INT_MAX : (int) round($dues[$id] * 100);
            $add = min($left, $cap - $shares[$id]);
            $shares[$id] += $add;
            $left -= $add;
        }

        return array_map(fn (int $cents) => (float) ($cents / 100), $shares);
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

    /**
     * A party's part-paid passports going to a country (user, 2026-12-05): ticked on an earlier
     * receipt, not paid off, not returned or deleted, with something still due. Every new
     * receipt of that party and country includes them until they are paid off.
     *
     * @return Collection<int, PassportEntry> by id
     */
    public static function openPartPaid(int $partyId, string $countryCode): Collection
    {
        $passports = PassportEntry::query()
            ->where('reference_id', $partyId)
            ->whereNull('current_return_id')
            ->whereNotNull('price')
            ->whereIn('company_id', DB::table('companies')->where('country_code', $countryCode)->select('id'))
            ->whereIn('id', DB::table('cash_receipt_passports')->select('passport_entry_id'))
            ->whereNotIn('id', DB::table('cash_receipt_passports as crp')
                ->join('cash_receipt_lines as l', 'l.id', '=', 'crp.cash_receipt_line_id')
                ->where('l.is_full_payment', true)
                ->select('crp.passport_entry_id'))
            ->get(['id', 'entry_no', 'company_id', 'price'])
            ->keyBy('id');
        $dues = self::dues($passports->keys()->all());

        return $passports->filter(fn (PassportEntry $p) => ($dues[$p->id] ?? 0) > 0.004);
    }
}

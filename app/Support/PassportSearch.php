<?php

namespace App\Support;

use App\Models\PassportEntry;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one passport search every list uses (the passport flow pages, All Passports, Returned
 * Passports, the agent pages and the Payment Report):
 * - digits only: the passport's SL (entry_no), exactly, and nothing else;
 * - anything else: the passport name or passport number contains it, plus any extra matches
 *   the list adds (e.g. the reference or company name).
 */
final class PassportSearch
{
    /**
     * @param  Builder<PassportEntry>  $query  a passport_entries query (or a whereHas on it)
     * @param  (Closure(Builder<PassportEntry>): mixed)|null  $orWhere  more text matches, OR-ed in
     */
    public static function apply(Builder $query, string $search, ?Closure $orWhere = null): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        if (self::isSerial($search)) {
            $query->where('passport_entries.entry_no', (int) $search);

            return;
        }

        $query->where(function (Builder $query) use ($search, $orWhere) {
            $query->where('passport_entries.passport_name', 'like', Like::contains($search))
                ->orWhere('passport_entries.passport_number', 'like', Like::contains((string) Normalize::passportNumber($search)));
            if ($orWhere !== null) {
                $orWhere($query);
            }
        });
    }

    /** Whether the search is an SL (digits only). */
    public static function isSerial(string $search): bool
    {
        return ctype_digit(trim($search));
    }
}

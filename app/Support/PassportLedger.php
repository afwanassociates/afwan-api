<?php

namespace App\Support;

use App\Enums\ApprovalStatus;
use App\Enums\PartyTransactionType;
use App\Enums\StepStatus;
use App\Models\Company;
use App\Models\PartyTransaction;
use App\Models\PassportEntry;
use App\Models\PassportStepRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a reference owes for its passports, on its ledger (user, 2026-12-19: not the whole visa
 * price at once): one receivable line per passport and step done (its medical slip charge, Fit,
 * Calling, Visa; Flight is the rest of the price), dated the day the step was done, so the balance is what is due now.
 * The lines follow the passport: its steps, price, reference, return (its return charge) and
 * deletion. The ledger page shows them grouped (App\Support\PartyLedger).
 *
 * They are system entries, approved at once: the amounts come from the rates only the accounts
 * head sets. Nobody edits or deletes them by hand (PartyTransaction::isManual()).
 */
class PassportLedger
{
    public static function sync(PassportEntry $passport): void
    {
        // Fresh: callers hold passports with only some columns, or written past the model.
        $passport = PassportEntry::withTrashed()->find($passport->id) ?? $passport;
        $charges = app(StepCharges::class);
        $steps = $passport->trashed() || $passport->reference_id === null ? [] : ($charges->breakdown($passport) ?? []);
        $lines = PartyTransaction::query()->where('passport_entry_id', $passport->id)->get();

        // Steps no longer owed (undone, or lines from before step charges).
        $lines->reject(fn (PartyTransaction $l) => $l->step_key !== null && isset($steps[$l->step_key]))
            ->each(fn (PartyTransaction $l) => $l->delete());
        if ($steps === []) {
            return;
        }

        $note = self::note($passport);
        $dates = self::dates($passport);
        foreach ($steps as $step => $amount) {
            $line = $lines->firstWhere('step_key', $step) ?? (new PartyTransaction)->forceFill([
                'passport_entry_id' => $passport->id,
                'step_key' => $step,
                'type' => PartyTransactionType::Receivable,
                'status' => ApprovalStatus::Approved,
                'approved_at' => now(),
            ]);
            $line->forceFill([
                'party_id' => $passport->reference_id,
                'date' => $dates[$step] ?? $line->date?->format('Y-m-d') ?? LocalDate::today()->toDateString(),
                'amount' => number_format($amount, 2, '.', ''),
                'note' => $note,
            ]);
            if ($line->isDirty()) {
                $line->save();
            }
        }
    }

    /**
     * Every passport of a query (all of them by default).
     *
     * @param  Builder<PassportEntry>|null  $passports
     */
    public static function syncAll(?Builder $passports = null): int
    {
        $count = 0;
        ($passports ?? PassportEntry::withTrashed())->chunkById(200, function ($chunk) use (&$count) {
            foreach ($chunk as $passport) {
                self::sync($passport);
                $count++;
            }
        });

        return $count;
    }

    /**
     * The day each step was done: the medical's date, each step record's date.
     *
     * @return array<string, string>
     */
    private static function dates(PassportEntry $passport): array
    {
        $workflow = app(Workflow::class);
        $dates = PassportStepRecord::query()
            ->where('passport_entry_id', $passport->id)
            ->where('status', StepStatus::Completed->value)
            ->orderBy('step_date')->orderBy('id')
            ->get()
            ->mapWithKeys(fn (PassportStepRecord $r) => [$r->step_key => $workflow->completedOn($r)])
            ->all();
        $medical = $passport->current_medical_id
            ? DB::table('medical_records')->where('id', $passport->current_medical_id)->value('medical_date')
            : null;
        if ($medical !== null) {
            $dates['medical'] = $medical;
        }
        if ($passport->medical_slip_date !== null) {
            $dates[StepCharges::SLIP] = $passport->medical_slip_date->toDateString();
        }

        return array_map(fn ($date) => substr((string) $date, 0, 10), array_filter($dates));
    }

    private static function note(PassportEntry $passport): string
    {
        $company = $passport->company_id
            ? Company::withTrashed()->whereKey($passport->company_id)->value('name')
            : null;

        return mb_substr("Passport #{$passport->entry_no} {$passport->passport_name}".($company ? " · {$company}" : '')
            .($passport->current_return_id !== null ? ' · returned' : ''), 0, 500);
    }
}

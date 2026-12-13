<?php

namespace App\Support;

use App\Models\PassportEntry;
use App\Models\PassportReturn;
use App\Models\StepRate;
use Illuminate\Support\Facades\DB;

/**
 * Step payments (user, 2026-12-10, from the agent sheet): a reference pays for its passports
 * step by step. Each step done adds that step's amount to what it owes now: Fit (medical fit),
 * Calling done, Visa done; Flight done makes the whole price due (Flight is the rest). The
 * amounts are the reference's own, the same for all its companies (step_rates, set by the
 * accounts head on the Party Rates "Passport step payment" tab, apart from the reference's
 * price); a reference without them
 * owes the whole price at once, as before. Nothing more than what is due now is received.
 *
 * A returned passport owes the steps it had done (none: nothing), locked on the passport when
 * it is returned (passport_entries.return_charge, return_step).
 */
class StepCharges
{
    /** The steps with an amount, in order: key => label (Flight is the rest of the price). */
    public const STEPS = ['medical' => 'Fit', 'calling' => 'Calling', 'visa' => 'Visa'];

    /** The step that makes the whole price due. */
    public const LAST = 'flight';

    /** step_rates column of each step. */
    public const COLUMNS = ['medical' => 'fit_amount', 'calling' => 'calling_amount', 'visa' => 'visa_amount'];

    /** @var array<int, array<string, float>>|null party id => step amounts */
    private ?array $rates = null;

    public function __construct(private readonly Workflow $workflow) {}

    /**
     * Every step a passport goes through after its passport step, in order: medical, calling,
     * visa, bmet, flight (the enabled ones).
     *
     * @return list<string>
     */
    public function order(): array
    {
        return ['medical', ...$this->workflow->recordStepKeys()];
    }

    /**
     * The last step a passport at $stage ($status) has done, or null (not even fit). Medical
     * counts once fit (an unfit passport owes nothing); a passport at a step has done the one
     * before it; a completed passport has done its flight.
     */
    public function reached(?string $stage, ?string $status): ?string
    {
        $records = $this->workflow->recordStepKeys();
        if ($stage === null || $stage === Workflow::PASSPORT) {
            return null;
        }
        if ($stage === 'medical') {
            return $status === 'fit' ? 'medical' : null;
        }
        if ($stage === Workflow::COMPLETED) {
            return $records[count($records) - 1] ?? null;
        }
        $index = array_search($stage, $records, true);

        return match (true) {
            $index === false => null,
            $index === 0 => 'medical',
            default => $records[$index - 1],
        };
    }

    /** Has a passport that reached $reached done $step? */
    public function done(?string $reached, string $step): bool
    {
        if ($reached === null) {
            return false;
        }
        $order = $this->order();
        $at = array_search($reached, $order, true);
        $index = array_search($step, $order, true);

        return $at !== false && $index !== false && $index <= $at;
    }

    /** "Fit", "Calling done", "Before fit", … */
    public function label(?string $step): string
    {
        return match (true) {
            $step === null => 'Before fit',
            $step === 'medical' => 'Fit',
            default => $this->workflow->label($step).' done',
        };
    }

    /**
     * A reference's step amounts, for all its companies (null: none set, the whole price is due).
     *
     * @return array<string, float>|null step => amount
     */
    public function amounts(?int $referenceId): ?array
    {
        if ($referenceId === null) {
            return null;
        }
        $this->rates ??= StepRate::query()->get()
            ->mapWithKeys(fn (StepRate $r) => [$r->party_id => self::amountsOf($r)])
            ->all();

        return $this->rates[$referenceId] ?? null;
    }

    /**
     * @return array<string, float> step => amount
     */
    public static function amountsOf(StepRate $rate): array
    {
        return array_map(fn (string $column) => (float) $rate->{$column}, self::COLUMNS);
    }

    /**
     * Set (null removes) a reference's step amounts. With $updateExisting, its
     * passports already returned (not cleared) take the new charge.
     *
     * @param  array<string, float>|null  $amounts  step => amount
     * @return array{returned: int}
     */
    public function set(int $referenceId, ?array $amounts, bool $updateExisting): array
    {
        if ($amounts === null) {
            StepRate::query()->where('party_id', $referenceId)->delete();
        } else {
            StepRate::query()->updateOrCreate(
                ['party_id' => $referenceId],
                collect(self::COLUMNS)->mapWithKeys(fn (string $column, string $step) => [$column => $amounts[$step] ?? 0])->all(),
            );
        }
        $this->forget();

        return ['returned' => $updateExisting ? $this->updateReturned($referenceId) : 0];
    }

    /** Forget the loaded amounts (after a change). */
    public function forget(): void
    {
        $this->rates = null;
    }

    /**
     * What a passport that reached $reached owes for its steps (null: no price and no amounts):
     * the amounts of the steps done, the whole price once its flight is done or when the
     * reference has no step amounts.
     *
     * @param  array<string, float>|null  $amounts
     */
    public function owedFor(?float $price, ?array $amounts, ?string $reached): ?float
    {
        if ($amounts === null || $reached === self::LAST) {
            return $price;
        }
        $sum = 0.0;
        foreach ($amounts as $step => $amount) {
            if ($this->done($reached, $step)) {
                $sum += $amount;
            }
        }

        return $price !== null ? min($price, round($sum, 2)) : round($sum, 2);
    }

    /** The step a passport has done (a returned one: where it was returned). */
    public function reachedOf(PassportEntry $passport): ?string
    {
        return $passport->current_return_id !== null
            ? $passport->return_step
            : $this->reached($passport->current_stage, $passport->stage_status);
    }

    /**
     * What a passport owes now (null: no price). Returned: its locked charge. Needs price,
     * reference_id, company_id, current_stage, stage_status, current_return_id, return_charge.
     */
    public function dueCost(PassportEntry $passport): ?float
    {
        if ($passport->current_return_id !== null) {
            return (float) ($passport->return_charge ?? 0);
        }

        return $this->owedFor(
            $passport->price !== null ? (float) $passport->price : null,
            $this->amounts($passport->reference_id),
            $this->reached($passport->current_stage, $passport->stage_status),
        );
    }

    /**
     * Lock the charge on a passport being returned: the amounts of the steps it had done
     * (nothing without step amounts, or before fit). A cleared passport keeps what it paid,
     * so its clearance stays true.
     *
     * @return array{return_charge: string, return_step: string|null}
     */
    public function lockFor(PassportEntry $passport, PassportReturn $return): array
    {
        $step = $this->reached($return->stage, $return->stage_status);

        return ['return_charge' => number_format($this->returnCharge($passport, $step), 2, '.', ''), 'return_step' => $step];
    }

    private function returnCharge(PassportEntry $passport, ?string $step): float
    {
        if ($passport->clearance_id !== null) {
            return max(0.0, PassportMoney::paidOf([$passport->id])[$passport->id] ?? 0.0);
        }
        $amounts = $this->amounts($passport->reference_id);
        if ($amounts === null || $step === null) {
            return 0.0;
        }

        return (float) $this->owedFor($passport->price !== null ? (float) $passport->price : null, $amounts, $step);
    }

    /**
     * After a reference's step amounts changed: its passports already returned (not cleared)
     * take the new charge. Returns how many changed.
     */
    public function updateReturned(int $referenceId): int
    {
        $this->forget();
        $updated = 0;
        PassportEntry::withTrashed()
            ->where('reference_id', $referenceId)
            ->whereNotNull('current_return_id')
            ->whereNull('clearance_id')
            ->get()
            ->each(function (PassportEntry $passport) use (&$updated) {
                $new = number_format($this->returnCharge($passport, $passport->return_step), 2, '.', '');
                if ((string) $passport->return_charge === $new) {
                    return;
                }
                DB::table('passport_entries')->where('id', $passport->id)->update(['return_charge' => $new]);
                $passport->setRawAttributes([...$passport->getAttributes(), 'return_charge' => $new], true);
                PassportLedger::sync($passport);
                $updated++;
            });

        return $updated;
    }
}

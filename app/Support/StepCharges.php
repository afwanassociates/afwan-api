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
 * amounts are the reference's own (step_rates, set by the accounts head on the Party Rates
 * "Passport step payment" tab, apart from the reference's price): for one company (user,
 * 2026-12-15) or else for all its companies; a reference without them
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

    /**
     * The medical slip charge (user, 2026-12-31): one amount for every reference, owed for each
     * passport once its first slip is issued, on top of its price. Locked on the passport then
     * (passport_entries.slip_charge), so a new amount counts for new slips only; still owed when
     * the passport is unfit or returned, removed only when its slip is cleared.
     */
    public const SLIP = 'slip';

    /** app_settings key of the slip charge (the accounts head sets it on Party Rates). */
    public const SLIP_SETTING = 'medical_slip_charge';

    public const SLIP_DEFAULT = 3700.0;

    /** Every charge on the ledger, in the order it falls due (money fills it in this order). */
    public const CHARGES = [self::SLIP, 'medical', 'calling', 'visa', self::LAST];

    /** step_rates column of each step. */
    public const COLUMNS = ['medical' => 'fit_amount', 'calling' => 'calling_amount', 'visa' => 'visa_amount'];

    /** @var array<string, array<string, float>>|null "party:company" ("party:" all companies) => step amounts */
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
     * A reference's step amounts for a company: its amounts for that company, else for all its
     * companies (null: none set, the whole price is due).
     *
     * @return array<string, float>|null step => amount
     */
    public function amounts(?int $referenceId, ?int $companyId = null): ?array
    {
        if ($referenceId === null) {
            return null;
        }
        $this->rates ??= StepRate::query()->get()
            ->mapWithKeys(fn (StepRate $r) => ["{$r->party_id}:{$r->company_id}" => self::amountsOf($r)])
            ->all();

        return ($companyId !== null ? ($this->rates["{$referenceId}:{$companyId}"] ?? null) : null)
            ?? $this->rates["{$referenceId}:"] ?? null;
    }

    /**
     * @return array<string, float> step => amount
     */
    public static function amountsOf(StepRate $rate): array
    {
        return array_map(fn (string $column) => (float) $rate->{$column}, self::COLUMNS);
    }

    /**
     * Set (null removes) a reference's step amounts for one company, or for all its companies
     * ($companyId null). With $updateExisting, its passports already returned (not cleared)
     * take the new charge: the company's only, or all of them.
     *
     * @param  array<string, float>|null  $amounts  step => amount
     * @return array{returned: int}
     */
    public function set(int $referenceId, ?int $companyId, ?array $amounts, bool $updateExisting): array
    {
        $row = StepRate::query()->where('party_id', $referenceId)
            ->when($companyId, fn ($q, int $id) => $q->where('company_id', $id), fn ($q) => $q->whereNull('company_id'));
        if ($amounts === null) {
            $row->delete();
        } else {
            $values = collect(self::COLUMNS)->mapWithKeys(fn (string $column, string $step) => [$column => $amounts[$step] ?? 0])->all();
            $existing = $row->first();
            $existing
                ? $existing->update($values)
                : StepRate::query()->create(['party_id' => $referenceId, 'company_id' => $companyId, ...$values]);
        }
        $this->forget();
        $returned = $updateExisting ? $this->updateReturned($referenceId, $companyId) : 0;
        // The ledger charges each done step: its lines follow the amounts.
        PassportLedger::syncAll(PassportEntry::withTrashed()->where('reference_id', $referenceId)
            ->when($companyId, fn ($q, int $id) => $q->where('company_id', $id)));

        return ['returned' => $returned];
    }

    /** The slip charge for a new slip now. */
    public static function slipRate(): float
    {
        return (float) app(Settings::class)->get(self::SLIP_SETTING, (string) self::SLIP_DEFAULT);
    }

    /** The slip charge a passport owes (0 without a slip). Needs slip_charge. */
    public static function slipOf(PassportEntry $passport): float
    {
        return round((float) ($passport->slip_charge ?? 0), 2);
    }

    /** Forget the loaded amounts (after a change). */
    public function forget(): void
    {
        $this->rates = null;
    }

    /**
     * What a passport that reached $reached owes for its steps (null: no price and no amounts):
     * the amounts of the steps done, the whole price once its flight is done. A reference
     * without step amounts owes the whole price once fit, nothing before (user, 2026-12-19).
     *
     * @param  array<string, float>|null  $amounts
     */
    public function owedFor(?float $price, ?array $amounts, ?string $reached): ?float
    {
        if ($amounts === null && $reached === null) {
            return $price === null ? null : 0.0;
        }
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
        $steps = $this->stepsCost($passport);

        return $steps === null ? null : round($steps + self::slipOf($passport), 2);
    }

    /** What a passport's steps cost now, without its slip charge (null: no price). */
    private function stepsCost(PassportEntry $passport): ?float
    {
        if ($passport->current_return_id !== null) {
            return (float) ($passport->return_charge ?? 0);
        }

        return $this->owedFor(
            $passport->price !== null ? (float) $passport->price : null,
            $this->amounts($passport->reference_id, $passport->company_id),
            $this->reached($passport->current_stage, $passport->stage_status),
        );
    }

    /**
     * What a passport owes now, by step (its sum is dueCost; null: no price): its slip charge,
     * each done step's amount, Flight the rest of the price. Without step amounts the whole price
     * is owed at Fit.
     *
     * @return array<string, float>|null step => amount (only steps owing something)
     */
    public function breakdown(PassportEntry $passport): ?array
    {
        $total = $this->stepsCost($passport);
        if ($total === null) {
            return null;
        }
        $slip = self::slipOf($passport);
        $left = round($total, 2);
        $reached = $this->reachedOf($passport);
        $amounts = $this->amounts($passport->reference_id, $passport->company_id);
        $steps = [];
        $last = 'medical';
        foreach ($amounts ?? [] as $step => $amount) {
            if (! $this->done($reached, $step)) {
                continue;
            }
            $last = $step;
            $take = round(min($left, $amount), 2);
            if ($take > 0) {
                $steps[$step] = $take;
                $left = round($left - $take, 2);
            }
        }
        if ($left > 0.004) {
            // The flight's rest; else a locked return charge over the amounts now.
            $key = $amounts !== null && $reached === self::LAST ? self::LAST : $last;
            $steps[$key] = round(($steps[$key] ?? 0) + $left, 2);
        }

        return $slip > 0 ? [self::SLIP => $slip, ...$steps] : $steps;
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
            return max(0.0, (PassportMoney::paidOf([$passport->id])[$passport->id] ?? 0.0) - self::slipOf($passport));
        }
        $amounts = $this->amounts($passport->reference_id, $passport->company_id);
        if ($amounts === null || $step === null) {
            return 0.0;
        }

        return (float) $this->owedFor($passport->price !== null ? (float) $passport->price : null, $amounts, $step);
    }

    /**
     * After a reference's step amounts changed: its passports already returned (not cleared)
     * take the new charge, the company's only when $companyId is given. Returns how many changed.
     */
    public function updateReturned(int $referenceId, ?int $companyId = null): int
    {
        $this->forget();
        $updated = 0;
        PassportEntry::withTrashed()
            ->where('reference_id', $referenceId)
            ->when($companyId, fn ($q, int $id) => $q->where('company_id', $id))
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

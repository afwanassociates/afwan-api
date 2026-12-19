<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\PassportEntry;
use App\Support\ReferenceMoney;
use App\Support\StepCharges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * GET /payment-report/steps — step payments by reference and company, as on the agent sheet
 * (user, 2026-12-10): for each step (Fit, Calling, Visa, Flight) how many passports have done
 * it, the reference's amount per passport, the total, what was paid toward it and what is due;
 * then the row's total due (passports at Fit, Calling or Visa done only). Only references with a fit passport (Fit qty above 0) for the
 * company are listed (user, 2026-12-15); the totals are theirs.
 *
 * - A step's total = passports done × its amount; Flight's = what is left of each flown
 *   passport's price (its rate when every flown passport has the same price).
 * - Paid = the reference's money (receipts, approved or waiting, less refunds) that pays for
 *   the row's passports, filled step by step: Fit first, then Calling, Visa, Flight.
 * - A returned passport counts for the steps it had done (its charge); a passport not fit
 *   yet costs nothing yet.
 * - A reference without step amounts for the company owes each passport's whole price once it
 *   is fit, nothing before (has_steps false: no step split).
 * - Money belongs to the reference, not to single passports (user, 2026-12-19): what is over on
 *   one passport pays the others. `ahead` is what nobody owes yet: its advance.
 */
class StepDuesController extends Controller
{
    /** The columns of the sheet, in order. */
    private const COLUMNS = [...StepCharges::STEPS, StepCharges::LAST => 'Flight'];

    public function __invoke(Request $request, StepCharges $steps): JsonResponse
    {
        $filters = $request->validate([
            'reference_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
            'company_id' => ['nullable', 'integer', Rule::exists('companies', 'id')],
            'country_code' => ['nullable', 'string', 'size:2'],
        ]);

        $passports = PassportEntry::query()
            ->whereNotNull('reference_id')
            ->when($filters['reference_id'] ?? null, fn ($q, int $id) => $q->where('reference_id', $id))
            ->when($filters['company_id'] ?? null, fn ($q, int $id) => $q->where('company_id', $id))
            ->when($filters['country_code'] ?? null, fn ($q, string $code) => $q->whereIn('company_id', DB::table('companies')->where('country_code', strtoupper($code))->select('id')))
            ->with(['reference:id,code,name,rl_number', 'company' => fn ($q) => $q->withTrashed()->select('id', 'name', 'country_code')])
            ->get(['id', 'reference_id', 'company_id', 'price', 'current_stage', 'stage_status', 'current_return_id', 'return_charge', 'return_step']);
        $ids = $passports->pluck('id')->all();
        // The references' money placed on their passports, step by step (App\Support\ReferenceMoney).
        $money = ReferenceMoney::of($passports->pluck('reference_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
        $paid = $money->all;
        $waiting = collect($ids)->mapWithKeys(fn (int $id) => [$id => round(($money->all[$id] ?? 0) - ($money->approved[$id] ?? 0), 2)])->all();

        $rows = $passports->groupBy(fn (PassportEntry $p) => "{$p->reference_id}:{$p->company_id}")
            ->map(fn (Collection $group) => $this->row($group, $steps, $paid, $waiting))
            // Only references with a fit passport for the company (user, 2026-12-15).
            ->filter(fn (array $row) => $row['steps']['medical']['qty'] > 0)
            ->sortBy(fn (array $row) => mb_strtolower($row['reference']['name'].' '.$row['company']['name']))
            ->values();
        // What is left of a reference's money (its advance) shows once, on its first row.
        $seen = [];
        $rows = $rows->map(function (array $row) use ($money, &$seen) {
            $id = $row['reference']['id'];
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $all = max(0.0, $money->advanceAll[$id] ?? 0);
                $row['ahead'] = round($row['ahead'] + $all, 2);
                $row['waiting'] = round($row['waiting'] + max(0.0, $all - max(0.0, $money->advance[$id] ?? 0)), 2);
            }

            return $row;
        });

        return response()->json([
            'steps' => collect(self::COLUMNS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'data' => $rows,
            'totals' => [
                'steps' => collect(self::COLUMNS)->keys()->mapWithKeys(fn (string $key) => [$key => [
                    'qty' => (int) $rows->sum(fn (array $r) => $r['steps'][$key]['qty']),
                    'total' => round((float) $rows->sum(fn (array $r) => $r['steps'][$key]['total']), 2),
                    'paid' => round((float) $rows->sum(fn (array $r) => $r['steps'][$key]['paid']), 2),
                    'due' => round((float) $rows->sum(fn (array $r) => $r['steps'][$key]['due']), 2),
                ]])->all(),
                'total' => round((float) $rows->sum('total'), 2),
                'paid' => round((float) $rows->sum('paid'), 2),
                'waiting' => round((float) $rows->sum('waiting'), 2),
                'due' => round((float) $rows->sum('due'), 2),
                'ahead' => round((float) $rows->sum('ahead'), 2),
            ],
        ]);
    }

    /**
     * @param  Collection<int, PassportEntry>  $group  one reference's passports for one company
     * @param  array<int, float>  $paid
     * @param  array<int, float>  $waiting
     * @return array<string, mixed>
     */
    private function row(Collection $group, StepCharges $steps, array $paid, array $waiting): array
    {
        $first = $group->first();
        $amounts = $steps->amounts($first->reference_id, $first->company_id);
        $cells = collect(self::COLUMNS)->map(fn () => ['qty' => 0, 'rate' => null, 'total' => 0.0, 'paid' => 0.0, 'due' => 0.0])->all();
        $owed = 0.0;
        $due = 0.0;
        // Every passport's due (fills the step cells' paid).
        $dueAll = 0.0;
        $ahead = 0.0;
        $flightRates = [];

        foreach ($group as $p) {
            $reached = $steps->reachedOf($p);
            $cost = (float) ($steps->dueCost($p) ?? 0);
            $own = (float) ($paid[$p->id] ?? 0);
            $owed += $cost;
            // Total due counts only passports at Fit, Calling or Visa done (user, 2026-12-15):
            // not those not fit yet, nor flown ones (the Flight column shows theirs).
            $passportDue = max(0.0, $cost - max(0.0, $own));
            $dueAll += $passportDue;
            if ($reached !== null && $reached !== StepCharges::LAST) {
                $due += $passportDue;
            }
            $ahead += max(0.0, $own - $cost);
            foreach (array_keys(self::COLUMNS) as $key) {
                if ($steps->done($reached, $key)) {
                    $cells[$key]['qty']++;
                }
            }
            if ($amounts !== null && $p->current_return_id === null && $reached === StepCharges::LAST && $p->price !== null) {
                $rest = max(0.0, (float) $p->price - array_sum($amounts));
                $flightRates[] = round($rest, 2);
                $cells[StepCharges::LAST]['total'] += $rest;
            }
        }

        if ($amounts !== null) {
            foreach ($amounts as $key => $amount) {
                $cells[$key]['rate'] = $amount;
                $cells[$key]['total'] = $cells[$key]['qty'] * $amount;
            }
            $cells[StepCharges::LAST]['rate'] = count(array_unique($flightRates)) === 1 ? $flightRates[0] : null;
        }

        // What was paid toward the done steps (not more than each passport owes) fills them in
        // order (Fit first); without step amounts there is no split.
        $paidSum = round((float) $group->sum(fn (PassportEntry $p) => $paid[$p->id] ?? 0), 2);
        $left = max(0.0, $owed - $dueAll);
        foreach ($cells as $key => $cell) {
            $take = min($left, $cell['total']);
            $cells[$key]['paid'] = round($take, 2);
            $cells[$key]['due'] = round($cell['total'] - $take, 2);
            $cells[$key]['total'] = round($cell['total'], 2);
            $left -= $take;
        }
        $owed = round($owed, 2);

        return [
            'reference' => ['id' => $first->reference_id, 'code' => $first->reference?->code, 'name' => (string) $first->reference?->name, 'rl_number' => $first->reference?->rl_number],
            'company' => ['id' => $first->company_id, 'name' => (string) $first->company?->name, 'country_code' => $first->company?->country_code],
            'has_steps' => $amounts !== null,
            'passports' => $group->count(),
            'steps' => $cells,
            // What the done steps cost, what was paid (waiting included) and what is due now.
            'total' => $owed,
            'paid' => $paidSum,
            'waiting' => round((float) $group->sum(fn (PassportEntry $p) => $waiting[$p->id] ?? 0), 2),
            'due' => round($due, 2),
            'ahead' => round($ahead, 2),
        ];
    }
}

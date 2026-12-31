<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\PartyType;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PartyCompanyRate;
use App\Models\StepRate;
use App\Support\PassportPricing;
use App\Support\Settings;
use App\Support\StepCharges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Passport prices for the payment report: companies' standard rates,
 * references' own rates for a company (no special price on one passport: removed
 * 2026-12-05).
 * The accounts head and the super admin read them; only the accounts head
 * changes them (routes/api.php).
 */
class PassportRatesController extends Controller
{
    /** Every company with its standard rate, and every reference rate. */
    public function index(): JsonResponse
    {
        $passports = DB::table('passport_entries')
            ->whereNull('deleted_at')
            ->whereNotNull('reference_id')
            ->selectRaw('company_id, count(*) as total, sum(case when price is null then 1 else 0 end) as no_price')
            ->groupBy('company_id')
            ->get()
            ->keyBy('company_id');

        return response()->json([
            'companies' => Company::query()
                ->orderBy('name')
                ->get(['id', 'name', 'country_code', 'rate', 'is_active'])
                ->map(fn (Company $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'country_code' => $c->country_code,
                    'is_active' => $c->is_active,
                    'rate' => $c->rate !== null ? (float) $c->rate : null,
                    'passports' => (int) ($passports[$c->id]->total ?? 0),
                    'no_price' => (int) ($passports[$c->id]->no_price ?? 0),
                ])->all(),
            'references' => PartyCompanyRate::query()
                ->with(['party:id,code,name', 'company:id,name,country_code,rate'])
                ->get()
                ->sortBy(fn (PartyCompanyRate $r) => mb_strtolower($r->party->name.' '.$r->company->name))
                ->map(fn (PartyCompanyRate $r) => [
                    'reference' => ['id' => $r->party->id, 'code' => $r->party->code, 'name' => $r->party->name],
                    'company' => ['id' => $r->company->id, 'name' => $r->company->name, 'country_code' => $r->company->country_code],
                    'rate' => (float) $r->rate,
                    'company_rate' => $r->company->rate !== null ? (float) $r->company->rate : null,
                ])->values()->all(),
        ]);
    }

    public function company(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'rate' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'update_existing' => ['boolean'],
        ]);

        return response()->json(DB::transaction(fn () => PassportPricing::setCompanyRate(
            $company,
            $data['rate'] !== null ? (float) $data['rate'] : null,
            (bool) ($data['update_existing'] ?? false),
        )));
    }

    public function reference(Request $request): JsonResponse
    {
        $data = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('type', PartyType::Client->value)],
            'company_id' => ['required', 'integer', Rule::exists('companies', 'id')],
            'rate' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'update_existing' => ['boolean'],
        ]);

        return response()->json(DB::transaction(fn () => PassportPricing::setReferenceRate(
            (int) $data['party_id'],
            (int) $data['company_id'],
            $data['rate'] !== null ? (float) $data['rate'] : null,
            (bool) ($data['update_existing'] ?? false),
        )));
    }

    /**
     * GET /payment-report/step-rates — every reference's passport step payment (user,
     * 2026-12-10): for all its companies (company null) or, used instead, for one company
     * (user, 2026-12-15), with the passports it covers and their lowest and highest price
     * (Flight is the rest of each passport's price). An all-companies row covers the passports
     * of the companies without their own row.
     */
    public function stepRates(): JsonResponse
    {
        $rates = StepRate::query()->with(['party:id,code,name', 'company:id,name,country_code'])->get();
        $own = $rates->whereNotNull('company_id')->groupBy('party_id')
            ->map(fn ($rows) => $rows->pluck('company_id')->all());

        return response()->json([
            'data' => $rates
                ->sortBy(fn (StepRate $r) => mb_strtolower($r->party->name).' '.($r->company ? '1 '.mb_strtolower($r->company->name) : '0'))
                ->map(function (StepRate $r) use ($own) {
                    $prices = $this->stepPrices($r->party_id, $r->company_id, $r->company_id === null ? ($own[$r->party_id] ?? []) : []);

                    return [
                        'id' => $r->id,
                        'reference' => ['id' => $r->party->id, 'code' => $r->party->code, 'name' => $r->party->name],
                        'company' => $r->company ? ['id' => $r->company->id, 'name' => $r->company->name, 'country_code' => $r->company->country_code] : null,
                        'steps' => StepCharges::amountsOf($r),
                        ...$prices,
                    ];
                })->values()->all(),
        ]);
    }

    /**
     * PUT /payment-report/step-rates — set a reference's passport step payment for one company
     * (company_id) or for all its companies (company_id null); steps null removes it (a company
     * then follows the all-companies amounts; with none, the whole price is due at once). It may
     * not add up to more than the lowest price of the passports it covers. With
     * update_existing, those passports already returned take the new charge (not cleared ones).
     */
    public function setStepRates(Request $request, StepCharges $charges): JsonResponse
    {
        $data = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('type', PartyType::Client->value)],
            'company_id' => ['nullable', 'integer', Rule::exists('companies', 'id')],
            'steps' => ['present', 'nullable', 'array:'.implode(',', array_keys(StepCharges::STEPS))],
            ...collect(StepCharges::STEPS)->keys()->mapWithKeys(fn (string $step) => ["steps.{$step}" => ['required_with:steps', 'numeric', 'min:0', 'max:9999999999']])->all(),
            'update_existing' => ['boolean'],
        ]);
        $partyId = (int) $data['party_id'];
        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;
        $steps = $data['steps'] === null ? null : collect(StepCharges::STEPS)->keys()
            ->mapWithKeys(fn (string $step) => [$step => round((float) $data['steps'][$step], 2)])->all();
        if ($steps !== null) {
            $except = $companyId === null
                ? StepRate::query()->where('party_id', $partyId)->whereNotNull('company_id')->pluck('company_id')->all()
                : [];
            $low = $this->stepPrices($partyId, $companyId, $except)['price_low'];
            if ($low !== null && array_sum($steps) - $low > 0.004) {
                throw ValidationException::withMessages(['steps' => 'Fit, Calling and Visa add up to more than the lowest price of '
                    .($companyId ? 'this party\'s passports for this company' : 'this party\'s passports').' (৳'.number_format($low, 2).'). Flight takes the rest of each price.']);
            }
        }

        return response()->json(DB::transaction(fn () => $charges->set($partyId, $companyId, $steps, (bool) ($data['update_existing'] ?? false))));
    }

    /** GET /payment-report/slip-charge — the medical slip charge, one for every reference. */
    public function slipCharge(): JsonResponse
    {
        return response()->json(['slip_charge' => StepCharges::slipRate()]);
    }

    /**
     * PUT /payment-report/slip-charge — the medical slip charge every reference pays per slip
     * (user, 2026-12-31). A new amount counts for slips issued from now on; passports that
     * already have a slip keep theirs.
     */
    public function setSlipCharge(Request $request, Settings $settings): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0', 'max:9999999999']]);
        $settings->set(StepCharges::SLIP_SETTING, number_format((float) $data['amount'], 2, '.', ''), $request->user());

        return response()->json(['slip_charge' => StepCharges::slipRate()]);
    }

    /**
     * The passports a step payment covers (one company's, or all but $except companies') and
     * their lowest and highest price.
     *
     * @param  list<int>  $except
     * @return array{passports: int, price_low: float|null, price_high: float|null}
     */
    private function stepPrices(int $partyId, ?int $companyId, array $except = []): array
    {
        $row = DB::table('passport_entries')->whereNull('deleted_at')->where('reference_id', $partyId)
            ->when($companyId, fn ($q, int $id) => $q->where('company_id', $id))
            ->when($companyId === null && $except !== [], fn ($q) => $q->whereNotIn('company_id', $except))
            ->selectRaw('count(*) as n, min(price) as low, max(price) as high')
            ->first();

        return [
            'passports' => (int) ($row->n ?? 0),
            'price_low' => $row?->low !== null ? (float) $row->low : null,
            'price_high' => $row?->high !== null ? (float) $row->high : null,
        ];
    }
}

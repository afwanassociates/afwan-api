<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\PartyType;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PartyCompanyRate;
use App\Models\StepRate;
use App\Support\PassportPricing;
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
     * 2026-12-10), the same for all its companies, with its passports and their lowest and
     * highest price (Flight is the rest of each passport's price).
     */
    public function stepRates(): JsonResponse
    {
        $passports = DB::table('passport_entries')->whereNull('deleted_at')->whereNotNull('reference_id')
            ->selectRaw('reference_id, count(*) as n, min(price) as low, max(price) as high')
            ->groupBy('reference_id')
            ->get()->keyBy('reference_id');

        return response()->json([
            'data' => StepRate::query()
                ->with('party:id,code,name')
                ->get()
                ->sortBy(fn (StepRate $r) => mb_strtolower($r->party->name))
                ->map(function (StepRate $r) use ($passports) {
                    $mine = $passports[$r->party_id] ?? null;

                    return [
                        'reference' => ['id' => $r->party->id, 'code' => $r->party->code, 'name' => $r->party->name],
                        'steps' => StepCharges::amountsOf($r),
                        'passports' => (int) ($mine->n ?? 0),
                        'price_low' => $mine?->low !== null ? (float) $mine->low : null,
                        'price_high' => $mine?->high !== null ? (float) $mine->high : null,
                    ];
                })->values()->all(),
        ]);
    }

    /**
     * PUT /payment-report/step-rates — set a reference's passport step payment (steps null
     * removes it: the whole price is due at once). It may not add up to more than the lowest
     * price of its passports. With update_existing, its passports already returned take the new
     * charge (not cleared ones).
     */
    public function setStepRates(Request $request, StepCharges $charges): JsonResponse
    {
        $data = $request->validate([
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('type', PartyType::Client->value)],
            'steps' => ['present', 'nullable', 'array:'.implode(',', array_keys(StepCharges::STEPS))],
            ...collect(StepCharges::STEPS)->keys()->mapWithKeys(fn (string $step) => ["steps.{$step}" => ['required_with:steps', 'numeric', 'min:0', 'max:9999999999']])->all(),
            'update_existing' => ['boolean'],
        ]);
        $steps = $data['steps'] === null ? null : collect(StepCharges::STEPS)->keys()
            ->mapWithKeys(fn (string $step) => [$step => round((float) $data['steps'][$step], 2)])->all();
        if ($steps !== null) {
            $low = DB::table('passport_entries')->whereNull('deleted_at')->where('reference_id', $data['party_id'])->min('price');
            if ($low !== null && array_sum($steps) - (float) $low > 0.004) {
                throw ValidationException::withMessages(['steps' => 'Fit, Calling and Visa add up to more than the lowest price of this party\'s passports (৳'.number_format((float) $low, 2).'). Flight takes the rest of each price.']);
            }
        }

        return response()->json(DB::transaction(fn () => $charges->set(
            (int) $data['party_id'],
            $steps,
            (bool) ($data['update_existing'] ?? false),
        )));
    }
}

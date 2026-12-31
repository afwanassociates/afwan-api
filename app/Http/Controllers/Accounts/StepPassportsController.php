<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\PassportEntry;
use App\Support\StepCharges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /payment-report/steps/passports — the passports behind one count of the step payment
 * report (user, 2026-12-30): one reference's passports for one company that have done the
 * step, counted as App\Http\Controllers\Accounts\StepDuesController counts them (a returned
 * passport for the steps it had done). Entry number order.
 */
class StepPassportsController extends Controller
{
    public function __invoke(Request $request, StepCharges $steps): JsonResponse
    {
        $filters = $request->validate([
            'reference_id' => ['required', 'integer', Rule::exists('parties', 'id')],
            'company_id' => ['required', 'integer', Rule::exists('companies', 'id')],
            'step' => ['required', 'string', Rule::in(StepCharges::CHARGES)],
        ]);

        $passports = PassportEntry::query()
            ->where('reference_id', $filters['reference_id'])
            ->where('company_id', $filters['company_id'])
            ->with(['reference:id,code,name,rl_number', 'company' => fn ($q) => $q->withTrashed()->select('id', 'name', 'country_code')])
            ->orderBy('entry_no')
            ->get(['id', 'entry_no', 'passport_name', 'passport_number', 'reference_id', 'company_id', 'current_stage', 'stage_status', 'current_return_id', 'return_step', 'slip_charge'])
            // The slip count: passports with a slip charge (user, 2026-12-31).
            ->filter(fn (PassportEntry $p) => $filters['step'] === StepCharges::SLIP
                ? StepCharges::slipOf($p) > 0
                : $steps->done($steps->reachedOf($p), $filters['step']))
            ->values();

        return response()->json([
            'data' => $passports->map(fn (PassportEntry $p) => [
                'id' => $p->id,
                'entry_no' => $p->entry_no,
                'passport_name' => $p->passport_name,
                'passport_number' => $p->passport_number,
                'reference' => ['id' => $p->reference_id, 'code' => $p->reference?->code, 'name' => (string) $p->reference?->name],
                'company' => ['id' => $p->company_id, 'name' => (string) $p->company?->name],
            ]),
        ]);
    }
}

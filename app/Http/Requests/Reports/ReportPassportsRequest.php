<?php

namespace App\Http\Requests\Reports;

use App\Enums\PartyKind;
use App\Enums\PartyType;
use App\Support\PassportPlaces;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * The passports behind a company or reference report number: one company's or reference's
 * (or all of them, for a totals row), optionally of one count column (place), and the
 * report's own filters.
 */
class ReportPassportsRequest extends CompanyPassportsRequest
{
    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'place' => ['sometimes', 'nullable', Rule::in(app(PassportPlaces::class)->columns())],
            'company_id' => ['sometimes', 'nullable', 'integer', 'exists:companies,id'],
            'reference_id' => ['sometimes', 'nullable', 'integer', Rule::exists('parties', 'id')->where('type', PartyType::Client->value)],
            // The totals rows: the reports' type (references) and country (companies) filters.
            'type' => ['sometimes', 'nullable', Rule::enum(PartyKind::class)],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
        ];
    }
}

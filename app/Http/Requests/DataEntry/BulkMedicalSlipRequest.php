<?php

namespace App\Http\Requests\DataEntry;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The medical slip dates of the passports ticked on Ready for Medical (user, 2026-12-27): a
 * date per passport (slips: [{passport_id, medical_slip_date}]), or one date for all
 * (passport_ids + medical_slip_date); one processing agent's passports only. The rest is checked in
 * App\Http\Controllers\DataEntry\BulkMedicalSlipController.
 */
class BulkMedicalSlipRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'slips' => ['required_without:passport_ids', 'array', 'min:1', 'max:500'],
            'slips.*.passport_id' => ['required', 'integer', 'distinct', 'exists:passport_entries,id'],
            'slips.*.medical_slip_date' => ['required', 'date_format:Y-m-d'],
            'passport_ids' => ['required_without:slips', 'array', 'min:1', 'max:500'],
            'passport_ids.*' => ['integer', 'distinct', 'exists:passport_entries,id'],
            'medical_slip_date' => ['required_with:passport_ids', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Passport id => its slip date.
     *
     * @return array<int, string>
     */
    public function dates(): array
    {
        if ($this->has('slips')) {
            return collect($this->validated('slips'))
                ->mapWithKeys(fn (array $slip) => [(int) $slip['passport_id'] => $slip['medical_slip_date']])->all();
        }

        return collect($this->validated('passport_ids'))
            ->mapWithKeys(fn ($id) => [(int) $id => $this->validated('medical_slip_date')])->all();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'passport_ids.required_without' => 'Tick at least one passport.',
            'slips.*.medical_slip_date.required' => 'Enter the medical slip date of every passport.',
            'medical_slip_date.required_with' => 'The medical slip date is required.',
        ];
    }
}

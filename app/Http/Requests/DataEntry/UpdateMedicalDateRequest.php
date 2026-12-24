<?php

namespace App\Http\Requests\DataEntry;

use App\Models\PassportEntry;
use App\Support\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * The date the passport goes (or went) for its medical and, optionally, its
 * medical centre (step 1 of "Mark as FIT" sends both; the re-test sends only
 * the date). The slip-date and result-lock rules are checked in
 * App\Services\MedicalService.
 */
class UpdateMedicalDateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        // "Today" is the Dhaka calendar date, not UTC's.
        return [
            'medical_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()->toDateString()],
            'medical_center_id' => ['sometimes', 'required', 'integer', $this->selectableCenter()],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'medical_date.before_or_equal' => 'The medical date cannot be in the future.',
            'medical_center_id.required' => 'Choose the medical center.',
            'medical_center_id.exists' => 'The selected medical centre does not exist or is inactive.',
        ];
    }

    /**
     * The centre must exist and be active (not deactivated, not deleted). The
     * passport's current centre is still accepted.
     */
    protected function selectableCenter(): Exists
    {
        $current = $this->passport()->medical_center_id;

        return Rule::exists('medical_centers', 'id')->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('is_active', true)->whereNull('deleted_at'))
            ->when($current, fn (Builder $query) => $query->orWhere('id', $current)));
    }

    public function passport(): PassportEntry
    {
        return $this->route('passport');
    }
}

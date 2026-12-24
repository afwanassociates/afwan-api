<?php

namespace App\Http\Requests\DataEntry;

use App\Models\PassportEntry;
use App\Support\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * The passport's medical slip (the client's "MYGRAM"). medical_slip_date must
 * be sent; null clears it (only allowed before a result is recorded, checked
 * in App\Services\MedicalService). No ordering rule against the medical date.
 *
 * medical_date and medical_center_id are optional here: they are entered in
 * step 1 of "Mark as FIT" (PATCH /medical-date). When sent, the date must be
 * today or earlier and the centre active (or the passport's current one).
 */
class UpdateMedicalSlipRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'medical_slip_date' => ['present', 'nullable', 'date_format:Y-m-d'],
            'medical_center_id' => ['sometimes', 'nullable', 'integer', $this->selectableCenter()],
            // "Today" is the Dhaka calendar date, not UTC's.
            'medical_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()->toDateString()],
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
            'medical_slip_date.present' => 'The medical slip date is required.',
            'medical_date.before_or_equal' => 'The medical date cannot be in the future.',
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

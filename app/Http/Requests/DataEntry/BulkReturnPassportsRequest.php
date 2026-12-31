<?php

namespace App\Http\Requests\DataEntry;

/**
 * Returning many passports to their owners at once: one receiver and date for all of them
 * (e.g. a reference collecting its passports), with the same rules as a single return.
 */
class BulkReturnPassportsRequest extends ReturnPassportRequest
{
    /** The most passports in one request (a step list's longest page). */
    public const MAX = 300;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'passport_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'passport_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'passport_ids.required' => 'Tick at least one passport.',
            'passport_ids.max' => 'Return at most '.self::MAX.' passports at a time.',
        ];
    }
}

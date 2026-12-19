<?php

namespace App\Http\Requests\MalaysiaAgents;

use App\Http\Requests\Accounts\StorePartyRequest;
use App\Support\Normalize;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Add or edit a Malaysia agent: the name is required; phone, address and notes are optional.
 */
class StoreMalaysiaAgentRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['name', 'phone', 'address', 'notes'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Normalize::name($this->input($field)) ?: null]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:'.StorePartyRequest::MOBILE_PATTERN],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the agent\'s name.',
            'phone.regex' => 'Enter a valid phone number (digits, spaces or dashes, optional +).',
        ];
    }
}

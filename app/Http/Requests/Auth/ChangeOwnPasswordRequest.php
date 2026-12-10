<?php

namespace App\Http\Requests\Auth;

use App\Enums\UserRole;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * A staff user changes their own password: the current one, then the new one twice.
 * The super admin is left out (their password is reset with the existing feature).
 */
class ChangeOwnPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->user()->hasRole(UserRole::SuperAdmin);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) {
                if (! is_string($value) || ! Hash::check($value, $this->user()->password)) {
                    $fail('The current password is not correct.');
                }
            }],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(8)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.required' => 'Enter your current password.',
            'password.required' => 'Enter the new password.',
            'password.confirmed' => 'The new passwords do not match.',
            'password.different' => 'The new password must be different from the current one.',
        ];
    }
}

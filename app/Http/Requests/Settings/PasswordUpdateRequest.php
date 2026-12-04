<?php

namespace App\Http\Requests\Settings;

use App\Concerns\RegistrationValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PasswordUpdateRequest extends FormRequest
{
    use RegistrationValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * A client who signed up with Google has no password to confirm
     * (User::needsFirstPassword): their first one is created here with no
     * current password, under exactly the rules a sign up uses — 12 to 32
     * characters on top of the site's password rules (spec 2026-12-04).
     * Every other account changes its password as before.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->createsFirstPassword()) {
            return [
                'password' => [...$this->passwordRules(), ...self::PASSWORD_LENGTH],
            ];
        }

        return [
            'current_password' => $this->currentPasswordRules(),
            'password' => $this->passwordRules(),
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        if (! $this->createsFirstPassword()) {
            return [];
        }

        return [
            'password.min' => __('Password must be between 12 and 32 characters long.'),
            'password.max' => __('Password must be between 12 and 32 characters long.'),
        ];
    }

    /**
     * Whether this request creates the account's first password.
     */
    public function createsFirstPassword(): bool
    {
        return (bool) $this->user()?->needsFirstPassword();
    }
}

<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Rules\SchoolEmailAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The first step of a student sign up: the school address a code goes to.
 *
 * Checked before anything is mailed, so this application never sends mail to
 * an address that could not have become an account — a personal address, or a
 * school address somebody already registered.
 */
class SendSchoolEmailCodeRequest extends FormRequest
{
    /**
     * Prepare the data for validation.
     *
     * Compared and stored the one way, trimmed and lowercased, exactly as the
     * full sign up form does in RegisterRequest.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('school_email'))) {
            $this->merge(['school_email' => mb_strtolower(trim($this->input('school_email')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, ValidationRule|Closure|string>>
     */
    public function rules(): array
    {
        return [
            'school_email' => [
                'required',
                'string',
                'max:255',
                new SchoolEmailAddress,
                /*
                 * Taken, unless the account behind it is one a teammate made
                 * that its owner never finished (User::awaitsRegistration):
                 * they register with it to set their name and password.
                 */
                function (string $attribute, mixed $value, Closure $fail): void {
                    $account = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $value)])->first();

                    if ($account !== null && ! $account->awaitsRegistration()) {
                        $fail(__('An account already uses this school email. Please log in instead.'));
                    }
                },
            ],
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
            'school_email.required' => __('Please enter your school email.'),
            'school_email.unique' => __('An account already uses this school email. Please log in instead.'),
        ];
    }
}

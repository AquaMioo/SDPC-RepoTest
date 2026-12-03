<?php

namespace App\Actions\Fortify;

use App\Concerns\RegistrationValidationRules;
use App\Models\User;
use App\Support\PendingSchoolEmailRegistration;
use App\Support\PersonName;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Finish an account a teammate made before the owner ever signed up.
 *
 * Before 2026-12-04, Add Teammates turned an unregistered school email into a
 * passwordless student account seated on the team (User::awaitsRegistration).
 * Its owner registers like anybody else — the school email is proved by its
 * code, or by the signed invitation link — and this completes that account
 * instead of refusing the address as taken: their own first and last name,
 * the password they choose, and the terms, through the same rules as every
 * sign up (RegistrationValidationRules). The account, its team, its team role
 * and any invitation waiting on the address are kept exactly as they are.
 */
class FinishInvitedAccount
{
    use RegistrationValidationRules;

    /**
     * Validate the sign up and complete the account with it.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function handle(User $account, array $input): User
    {
        Validator::make($input, $this->registrationRules($input), $this->registrationMessages())->validate();

        /* Saved title-cased, the same as any sign up (PersonName). */
        $firstName = PersonName::format((string) $input['first_name']);
        $lastName = PersonName::format((string) $input['last_name']);

        $account->forceFill([
            'name' => trim($firstName.' '.$lastName),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'password' => $input['password'],
            /* The address was just proved, by its code or the signed invitation link. */
            'email_verified_at' => $account->email_verified_at ?? now(),
        ])->save();

        PendingSchoolEmailRegistration::forget();

        return $account;
    }
}

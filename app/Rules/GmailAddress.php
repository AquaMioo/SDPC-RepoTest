<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A real Gmail inbox that no account already holds: `<username>@gmail.com`.
 *
 * Sign up proves an address by mailing it a code, and that alone cannot tell a
 * permanent inbox from a throwaway one: a temporary-mail site receives the code
 * as readily as anybody. The disposable-domain list only knows the domains it
 * has heard of, so a new generator domain passed it. Accepting gmail.com alone
 * closes that, but "Gmail" generators hand out one shared inbox many times over,
 * using the two aliases Gmail delivers to the same mailbox:
 *
 * - a "+tag" after the username (jdoe+x7@gmail.com reaches jdoe@gmail.com), and
 * - dots, which Gmail ignores (j.d.o.e@gmail.com is jdoe@gmail.com).
 *
 * So the username must follow Gmail's own rules, carry no "+tag", and use at
 * most MAX_PERIODS dots, and its canonical form — dots and tag removed — must
 * not belong to any account yet. One inbox can then only ever open one account.
 * Nobody loses anything: the dots are optional to Gmail, so the same person can
 * type the address without them and still receives the code.
 */
class GmailAddress implements ValidationRule
{
    /** The only domain an account may register with. */
    public const DOMAIN = 'gmail.com';

    /** Dots a real username needs at most: "first.middle.last". */
    public const MAX_PERIODS = 2;

    /** Letters, digits and single dots, starting and ending with a letter or digit, 6-30 long. */
    private const USERNAME = '/^(?=.{6,30}$)[a-z0-9](?:\.?[a-z0-9])*$/';

    /**
     * The address Gmail actually delivers to: lowercased, without dots or a "+tag".
     */
    public static function canonical(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false) {
            return $email;
        }

        $username = strtok(substr($email, 0, $at), '+') ?: '';

        return str_replace('.', '', $username).'@'.substr($email, $at + 1);
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $email = mb_strtolower(trim($value));
        $at = strrpos($email, '@');
        $username = $at === false ? '' : substr($email, 0, $at);
        $domain = $at === false ? '' : substr($email, $at + 1);

        if ($domain !== self::DOMAIN) {
            $fail(__('Please use a Gmail address (ending in @gmail.com).'));

            return;
        }

        if (str_contains($username, '+')) {
            $fail(__('Use your Gmail address without a "+" alias.'));

            return;
        }

        if (preg_match(self::USERNAME, $username) !== 1) {
            $fail(__('This is not a valid Gmail address.'));

            return;
        }

        if (substr_count($username, '.') > self::MAX_PERIODS) {
            $fail(__('Enter your Gmail address without the extra dots — Gmail delivers to it either way.'));

            return;
        }

        if ($this->isTaken($email)) {
            $fail(__('An account already uses this Gmail address. Please log in instead.'));
        }
    }

    /**
     * Determine if any account already holds this inbox, under any dotted spelling.
     */
    private function isTaken(string $email): bool
    {
        $key = str_replace('.', '', self::canonical($email));

        return User::query()
            ->whereRaw("REPLACE(LOWER(email), '.', '') = ?", [$key])
            ->orWhereRaw("REPLACE(LOWER(COALESCE(google_email, '')), '.', '') = ?", [$key])
            ->exists();
    }
}

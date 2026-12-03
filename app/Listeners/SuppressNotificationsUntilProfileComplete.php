<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\Auth\AccountAccessBlocked;
use App\Notifications\Auth\EmailOneTimePassword;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * No notification reaches a student whose profile is unfinished.
 *
 * Until a student has a Description and at least one skill (spec 2026-12-03)
 * the notification system is off for them: nothing is written to their bell,
 * broadcast to their screen or mailed. Returning false here is how Laravel
 * cancels a send, one channel at a time. Once the profile is complete
 * (User::syncProfileCompletion) notifications flow again with no other step.
 *
 * Only what keeps the account itself usable still goes out: sign-in and
 * verification codes, a password reset, and the "someone tried to sign in"
 * alert. (The batch invite's "how to log in" email went with the accounts it
 * used to create, 2026-12-04: Add Teammates only sends invitations now.)
 *
 * Picked up by event discovery, like the other listeners in this directory.
 */
class SuppressNotificationsUntilProfileComplete
{
    /**
     * Notifications about the account itself, sent whatever the profile says.
     *
     * @var list<class-string>
     */
    private const ALWAYS_SENT = [
        EmailOneTimePassword::class,
        AccountAccessBlocked::class,
        ResetPassword::class,
        VerifyEmail::class,
    ];

    /**
     * Cancel the send for a student who has not completed their profile.
     *
     * Null lets the send go ahead without halting any other listener; only
     * false stops it.
     */
    public function handle(NotificationSending $event): ?bool
    {
        if (! $event->notifiable instanceof User || ! $event->notifiable->mustCompleteProfile()) {
            return null;
        }

        foreach (self::ALWAYS_SENT as $always) {
            if ($event->notification instanceof $always) {
                return null;
            }
        }

        return false;
    }
}

<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\Meeting;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The limits on booking a call for later.
 *
 * A meeting is booked at any future time up to MAX_DAYS_AHEAD days ahead —
 * never in the past, and with no time-of-day restriction (owner, 2026-12-03).
 *
 * Each project conversation holds ONE active scheduled meeting at a time,
 * shared by everybody in it — the client, the student representative and the
 * teammates in the chat (spec 2026-12-04). While it is active nobody books
 * another on that conversation; they reschedule or cancel the one there is.
 * Once it is cancelled, its call has ended, or its time has passed with
 * nobody joining (Meeting::activeBooking), the conversation can book again.
 * Every conversation is counted on its own: a booking on one project never
 * holds up another. The per-person "three per 24-hour period" counter this
 * replaces is gone.
 */
final class MeetingScheduling
{
    /** How far ahead a meeting may be booked, in days from today. */
    public const MAX_DAYS_AHEAD = 21;

    /**
     * The latest moment a meeting may be booked for: the end of the day
     * MAX_DAYS_AHEAD days from today, on the application's clock.
     */
    public static function latestAllowed(): CarbonInterface
    {
        return now()->addDays(self::MAX_DAYS_AHEAD)->endOfDay();
    }

    /**
     * Whether the conversation already holds its one active scheduled meeting.
     */
    public static function hasActiveBooking(Conversation $conversation): bool
    {
        return Meeting::query()
            ->where('conversation_id', $conversation->id)
            ->activeBooking()
            ->exists();
    }

    /**
     * Why the conversation cannot book another meeting right now, or null when it can.
     *
     * Call inside a transaction: the conversation's row is locked first, so
     * two members booking at the same moment are answered one after the
     * other and only the first gets the slot.
     */
    public static function refusal(Conversation $conversation): ?string
    {
        DB::table('conversations')->where('id', $conversation->id)->lockForUpdate()->get();

        return self::hasActiveBooking($conversation)
            ? __('This conversation already has a scheduled meeting. Reschedule or cancel it to set a different time.')
            : null;
    }

    /**
     * The scheduler's limits as the screen shows them.
     *
     * @return array{maxDaysAhead: int}
     */
    public static function forScreen(): array
    {
        return [
            'maxDaysAhead' => self::MAX_DAYS_AHEAD,
        ];
    }
}

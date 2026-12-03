<?php

namespace App\Support;

use App\Models\Meeting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The limits on booking a call for later (owner, 2026-12-03).
 *
 * A meeting is booked at any future time up to MAX_DAYS_AHEAD days ahead —
 * never in the past, and with no time-of-day restriction. And each person
 * books at most MAX_PER_PERIOD meetings per scheduling period: a period
 * starts with the first meeting they book and lasts PERIOD_HOURS hours from
 * that moment, not until midnight. The next booking after it ends starts a
 * new one.
 *
 * The period is read back from the meetings the person booked (created_by,
 * with a scheduled_at), so nothing in the browser — a refresh, logging out,
 * another device — can reset it. Rescheduling or cancelling books nothing
 * new; a booking that was later cancelled still counts as one made.
 */
final class MeetingScheduling
{
    /** How far ahead a meeting may be booked, in days from today. */
    public const MAX_DAYS_AHEAD = 21;

    /** Meetings one person may book per scheduling period. */
    public const MAX_PER_PERIOD = 3;

    /** How long a scheduling period lasts from its first booking. */
    public const PERIOD_HOURS = 24;

    /**
     * The latest moment a meeting may be booked for: the end of the day
     * MAX_DAYS_AHEAD days from today, on the application's clock.
     */
    public static function latestAllowed(): CarbonInterface
    {
        return now()->addDays(self::MAX_DAYS_AHEAD)->endOfDay();
    }

    /**
     * Where the person stands in their current scheduling period.
     *
     * @return array{used: int, max: int, remaining: int, startedAt: CarbonInterface|null, resetsAt: CarbonInterface|null}
     */
    public static function periodFor(User $user): array
    {
        $start = null;
        $used = 0;

        $bookedAt = Meeting::query()
            ->where('created_by', $user->id)
            ->whereNotNull('scheduled_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('created_at');

        foreach ($bookedAt as $at) {
            if ($start === null || $at->greaterThanOrEqualTo($start->copy()->addHours(self::PERIOD_HOURS))) {
                $start = $at;
                $used = 1;
            } else {
                $used++;
            }
        }

        $resetsAt = $start?->copy()->addHours(self::PERIOD_HOURS);

        /* The last period is over: the next booking starts a new one. */
        if ($resetsAt === null || now()->greaterThanOrEqualTo($resetsAt)) {
            return ['used' => 0, 'max' => self::MAX_PER_PERIOD, 'remaining' => self::MAX_PER_PERIOD, 'startedAt' => null, 'resetsAt' => null];
        }

        return [
            'used' => $used,
            'max' => self::MAX_PER_PERIOD,
            'remaining' => max(0, self::MAX_PER_PERIOD - $used),
            'startedAt' => $start,
            'resetsAt' => $resetsAt,
        ];
    }

    /**
     * Why the person cannot book another meeting right now, or null when they can.
     *
     * Call inside a transaction: the person's row is locked first, so two
     * bookings sent at once are counted one after the other.
     */
    public static function refusal(User $user): ?string
    {
        DB::table('users')->where('id', $user->id)->lockForUpdate()->get();

        $period = self::periodFor($user);

        if ($period['remaining'] > 0) {
            return null;
        }

        return __('You have already scheduled :max meetings in your current :hours-hour scheduling period. You can schedule again from :when.', [
            'max' => self::MAX_PER_PERIOD,
            'hours' => self::PERIOD_HOURS,
            'when' => $period['resetsAt']?->format('M j, Y g:i A'),
        ]);
    }

    /**
     * The period as the scheduler shows it.
     *
     * @return array{used: int, max: int, remaining: int, resetsAt: string|null, maxDaysAhead: int}
     */
    public static function forScreen(User $user): array
    {
        $period = self::periodFor($user);

        return [
            'used' => $period['used'],
            'max' => $period['max'],
            'remaining' => $period['remaining'],
            'resetsAt' => $period['resetsAt']?->toIso8601String(),
            'maxDaysAhead' => self::MAX_DAYS_AHEAD,
        ];
    }
}

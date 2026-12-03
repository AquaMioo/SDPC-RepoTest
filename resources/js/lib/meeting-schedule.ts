/**
 * The meeting scheduler's rules, in the browser (owner, 2026-12-03).
 *
 * The same limits the server holds (App\Support\MeetingScheduling and the
 * meeting requests): any future moment at any hour of the day, never in the
 * past, and no later than MAX_DAYS_AHEAD days from today. Times are the
 * viewer's own clock, like the rest of the meeting screens (lib/meeting-time).
 *
 * No imports, so the module runs on its own under Node and is tested from
 * PHPUnit the way the posting meter is.
 */

/** How far ahead a meeting may be booked, in days from today. */
export const MAX_DAYS_AHEAD = 21;

export type Meridiem = 'AM' | 'PM';

/** A meeting time as the picker holds it: a date and a 12-hour clock. */
export type MeetingTimeParts = {
    /** YYYY-MM-DD on the viewer's calendar. */
    date: string;
    /** 1 to 12. */
    hour: number;
    /** 0 to 59. */
    minute: number;
    meridiem: Meridiem;
};

const pad = (value: number): string => String(value).padStart(2, '0');

/** YYYY-MM-DD for a moment on the viewer's own calendar (not UTC). */
export function localDate(at: Date): string {
    return `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}`;
}

/**
 * One step around a closed cycle of whole numbers, wrapping at both ends.
 *
 * The hour wheel runs 1..12 and the minute wheel 0..59: past the last value
 * it carries on from the first, and before the first it carries on from the
 * last, however far the wheel is turned in one go.
 */
export function stepInCycle(
    value: number,
    step: number,
    min: number,
    max: number,
): number {
    const size = max - min + 1;

    return ((((value - min + step) % size) + size) % size) + min;
}

/** The first and last dates a meeting may be booked on, from today. */
export function meetingDateBounds(now: Date = new Date()): {
    min: string;
    max: string;
} {
    const last = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    last.setDate(last.getDate() + MAX_DAYS_AHEAD);

    return { min: localDate(now), max: localDate(last) };
}

/** The picker's parts as a datetime-local value: YYYY-MM-DDTHH:mm, 24-hour. */
export function composeMeetingTime(parts: MeetingTimeParts): string {
    const hour24 = (parts.hour % 12) + (parts.meridiem === 'PM' ? 12 : 0);

    return `${parts.date}T${pad(hour24)}:${pad(parts.minute)}`;
}

/** A datetime-local value back into the picker's parts. */
export function splitMeetingTime(value: string): MeetingTimeParts {
    const [date, time = '00:00'] = value.split('T');
    const [hours, minutes] = time.split(':').map(Number);

    return {
        date,
        hour: hours % 12 === 0 ? 12 : hours % 12,
        minute: minutes,
        meridiem: hours >= 12 ? 'PM' : 'AM',
    };
}

/** A stored ISO moment as a datetime-local value on the viewer's clock. */
export function toLocalValue(iso: string): string {
    const at = new Date(iso);

    return `${localDate(at)}T${pad(at.getHours())}:${pad(at.getMinutes())}`;
}

/** What the picker opens on: the start of the next hour. */
export function defaultMeetingTime(now: Date = new Date()): string {
    const next = new Date(now.getTime());
    next.setMinutes(0, 0, 0);
    next.setHours(next.getHours() + 1);

    return `${localDate(next)}T${pad(next.getHours())}:00`;
}

/**
 * Why the picked time cannot be booked, or null when it can.
 *
 * Only two things are refused: a moment that has already passed, and a date
 * past the 21-day window. The hour of day never is.
 */
export function meetingTimeProblem(
    value: string,
    now: Date = new Date(),
): string | null {
    if (value === '' || Number.isNaN(new Date(value).getTime())) {
        return 'Pick a date and time.';
    }

    if (new Date(value).getTime() <= now.getTime()) {
        return 'Pick a time in the future.';
    }

    if (value.split('T')[0] > meetingDateBounds(now).max) {
        return `Pick a date within the next ${MAX_DAYS_AHEAD} days.`;
    }

    return null;
}

import { CaretDownIcon, CaretUpIcon } from '@phosphor-icons/react';
import { useEffect, useRef } from 'react';
import type { CSSProperties, KeyboardEvent, TouchEvent } from 'react';

import {
    composeMeetingTime,
    meetingDateBounds,
    splitMeetingTime,
    stepInCycle,
} from '@/lib/meeting-schedule';
import type { Meridiem } from '@/lib/meeting-schedule';

const MUTED = 'color-mix(in srgb, var(--color-text) 45%, transparent)';

/** Wheel movement (in pixels) that turns a wheel by one value. */
const WHEEL_STEP = 40;

/** Finger travel (in pixels) that turns a wheel by one value. */
const TOUCH_STEP = 24;

const pad = (value: number): string => String(value).padStart(2, '0');

/**
 * The date and time of a call booked for later (owner, 2026-12-03).
 *
 * Replaces the browser's own date-time box, whose hour and minute lists
 * stopped at their ends and greyed out times by the clock rather than by the
 * day picked. Here the date comes from a date box bounded to today through 21
 * days ahead; the hour (1-12) and minute (00-59) are wheels that loop in both
 * directions — past 12 comes 1, before 1 comes 12, past 59 comes 00 — and AM
 * or PM is picked beside them. The value stays the YYYY-MM-DDTHH:mm string the
 * old box gave, so booking and rescheduling send exactly what they did.
 */
export default function MeetingTimePicker({
    id,
    value,
    onChange,
}: {
    id: string;
    /** YYYY-MM-DDTHH:mm on the viewer's clock. */
    value: string;
    onChange: (value: string) => void;
}) {
    const parts = splitMeetingTime(value);
    const bounds = meetingDateBounds();

    const set = (change: Partial<typeof parts>) =>
        onChange(composeMeetingTime({ ...parts, ...change }));

    return (
        <div
            data-test="meeting-time-picker"
            style={{
                display: 'flex',
                flexWrap: 'wrap',
                alignItems: 'center',
                gap: 10,
            }}
        >
            <input
                id={id}
                type="date"
                className="input"
                aria-label="Meeting date"
                min={bounds.min}
                max={bounds.max}
                value={parts.date}
                onChange={(event) => {
                    if (event.target.value !== '') {
                        set({ date: event.target.value });
                    }
                }}
                style={{ width: 'auto', minWidth: 150 }}
            />

            <div
                style={{ display: 'flex', alignItems: 'center', gap: 4 }}
                aria-label="Meeting time"
                role="group"
            >
                <LoopingWheel
                    label="Hour"
                    testId="meeting-hour"
                    value={parts.hour}
                    min={1}
                    max={12}
                    format={String}
                    onChange={(hour) => set({ hour })}
                />
                <span aria-hidden="true" style={{ fontWeight: 600 }}>
                    :
                </span>
                <LoopingWheel
                    label="Minute"
                    testId="meeting-minute"
                    value={parts.minute}
                    min={0}
                    max={59}
                    format={pad}
                    onChange={(minute) => set({ minute })}
                />

                <div
                    role="group"
                    aria-label="AM or PM"
                    style={{
                        display: 'inline-flex',
                        flexDirection: 'column',
                        marginLeft: 6,
                        border: '1px solid var(--color-divider)',
                        borderRadius: 'var(--radius-md)',
                        overflow: 'hidden',
                    }}
                >
                    {(['AM', 'PM'] as Meridiem[]).map((meridiem) => (
                        <button
                            key={meridiem}
                            type="button"
                            aria-pressed={parts.meridiem === meridiem}
                            data-test={`meeting-${meridiem.toLowerCase()}`}
                            onClick={() => set({ meridiem })}
                            style={{
                                padding: '4px 10px',
                                border: 0,
                                font: 'inherit',
                                fontSize: 12.5,
                                cursor: 'pointer',
                                background:
                                    parts.meridiem === meridiem
                                        ? 'var(--color-accent)'
                                        : 'var(--color-surface)',
                                color:
                                    parts.meridiem === meridiem
                                        ? 'var(--color-bg)'
                                        : 'var(--color-text)',
                            }}
                        >
                            {meridiem}
                        </button>
                    ))}
                </div>
            </div>
        </div>
    );
}

/**
 * A wheel of whole numbers that never stops at its ends.
 *
 * Scrolling down (wheel, swipe up, the lower caret, the value below, or the
 * Down arrow) moves to the next value and scrolling up to the previous one,
 * wrapping around in both directions (stepInCycle).
 */
function LoopingWheel({
    label,
    testId,
    value,
    min,
    max,
    format,
    onChange,
}: {
    label: string;
    testId: string;
    value: number;
    min: number;
    max: number;
    format: (value: number) => string;
    onChange: (value: number) => void;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const latest = useRef({ value, onChange });
    const touchY = useRef<number | null>(null);

    useEffect(() => {
        latest.current = { value, onChange };
    });

    /*
     * Moves from the value last handed out, not the last one rendered, so a
     * burst of wheel events between two renders still counts every step.
     */
    const turn = (steps: number) => {
        const next = stepInCycle(latest.current.value, steps, min, max);

        latest.current = { ...latest.current, value: next };
        latest.current.onChange(next);
    };

    /*
     * Attached by hand rather than through onWheel: React listens for wheel
     * passively, and without preventDefault the page scrolls along with the
     * wheel. A mouse notch is one step; small trackpad movements add up until
     * they make a whole one.
     */
    useEffect(() => {
        const element = ref.current;

        if (element === null) {
            return;
        }

        let travelled = 0;

        const move = (steps: number) => {
            const next = stepInCycle(latest.current.value, steps, min, max);

            latest.current = { ...latest.current, value: next };
            latest.current.onChange(next);
        };

        const onWheel = (event: WheelEvent) => {
            event.preventDefault();

            /* A mouse wheel's notch is one value, however far it reports. */
            if (
                event.deltaMode !== WheelEvent.DOM_DELTA_PIXEL ||
                Math.abs(event.deltaY) >= WHEEL_STEP
            ) {
                travelled = 0;
                move(Math.sign(event.deltaY));

                return;
            }

            travelled += event.deltaY;

            const steps = Math.trunc(travelled / WHEEL_STEP);

            if (steps !== 0) {
                travelled -= steps * WHEEL_STEP;
                move(steps);
            }
        };

        element.addEventListener('wheel', onWheel, { passive: false });

        return () => element.removeEventListener('wheel', onWheel);
    }, [min, max]);

    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            turn(1);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            turn(-1);
        }
    };

    const onTouchMove = (event: TouchEvent<HTMLDivElement>) => {
        if (touchY.current === null) {
            return;
        }

        const y = event.touches[0].clientY;
        const steps = Math.trunc((touchY.current - y) / TOUCH_STEP);

        if (steps !== 0) {
            touchY.current -= steps * TOUCH_STEP;
            turn(steps);
        }
    };

    const ghost: CSSProperties = {
        border: 0,
        background: 'none',
        padding: '1px 0',
        font: 'inherit',
        fontSize: 12,
        color: MUTED,
        cursor: 'pointer',
        width: '100%',
    };

    return (
        <div
            ref={ref}
            role="spinbutton"
            tabIndex={0}
            aria-label={label}
            aria-valuemin={min}
            aria-valuemax={max}
            aria-valuenow={value}
            aria-valuetext={format(value)}
            data-test={testId}
            onKeyDown={onKeyDown}
            onTouchStart={(event) => {
                touchY.current = event.touches[0].clientY;
            }}
            onTouchMove={onTouchMove}
            onTouchEnd={() => {
                touchY.current = null;
            }}
            style={{
                display: 'flex',
                flexDirection: 'column',
                alignItems: 'center',
                width: 46,
                border: '1px solid var(--color-divider)',
                borderRadius: 'var(--radius-md)',
                background: 'var(--color-surface)',
                touchAction: 'none',
                userSelect: 'none',
            }}
        >
            <button
                type="button"
                tabIndex={-1}
                aria-label={`Previous ${label.toLowerCase()}`}
                onClick={() => turn(-1)}
                style={{ ...ghost, display: 'grid', placeItems: 'center' }}
            >
                <CaretUpIcon size={12} />
            </button>
            <button
                type="button"
                tabIndex={-1}
                aria-hidden="true"
                onClick={() => turn(-1)}
                style={ghost}
            >
                {format(stepInCycle(value, -1, min, max))}
            </button>
            <span
                style={{
                    width: '100%',
                    textAlign: 'center',
                    padding: '2px 0',
                    fontSize: 15,
                    fontWeight: 600,
                    fontVariantNumeric: 'tabular-nums',
                    background:
                        'color-mix(in srgb, var(--color-accent) 14%, transparent)',
                }}
            >
                {format(value)}
            </span>
            <button
                type="button"
                tabIndex={-1}
                aria-hidden="true"
                onClick={() => turn(1)}
                style={ghost}
            >
                {format(stepInCycle(value, 1, min, max))}
            </button>
            <button
                type="button"
                tabIndex={-1}
                aria-label={`Next ${label.toLowerCase()}`}
                onClick={() => turn(1)}
                style={{ ...ghost, display: 'grid', placeItems: 'center' }}
            >
                <CaretDownIcon size={12} />
            </button>
        </div>
    );
}

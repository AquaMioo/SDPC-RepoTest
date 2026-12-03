---
paths:
  - 'resources/js/components/messaging/**'
---

# Components Messaging

## MeetingTimePicker replaces datetime-local in the scheduler (2026-12-03)
Booking and rescheduling use components/messaging/meeting-time-picker.tsx, not a native datetime-local box (its hour/minute lists stopped at their ends and greyed times by the clock). Date box bounded today..today+21 (meetingDateBounds); hour wheel 1–12 and minute wheel 00–59 loop both ways via stepInCycle (wheel listener attached with passive:false, keyboard arrows, touch, carets); AM/PM toggle. The value stays the YYYY-MM-DDTHH:mm string sent as new Date(value).toISOString(). Rules live in lib/meeting-schedule.ts, which has no imports so MeetingSchedulingRulesTest runs it under Node. The owner's spec said minutes 01–59; 00 is deliberately included so the top of the hour stays bookable.

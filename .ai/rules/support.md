---
paths:
  - app/Support/StudentTier.php
  - app/Support/MeetingScheduling.php
---

# Support

## Student tiers cap active projects; they never decide visibility
Since 2026-11-28 (spec), App\Support\StudentTier is the only place that counts a student's projects. Tier I (default) = 1 active project; Tier II (from the first genuinely completed project) = up to 3. Completed = project_ratings + agreements the student signed with status Completed, EXCLUDING agreements with an accepted Termination contract_request (a termination also runs CompleteProject and writes ratings, so it must be filtered out). Active = Accepted applications on unfinished projects held by the student OR anyone on their team (teamSide). Every door into work checks isAtCapacity inside the transaction after StudentTier::lockFor(): ProjectBoardController::apply, RespondToApplication (client accepts), RespondToInvitation (student accepts), InviteStudentRequest. Tiers never hide anyone: clients see every student (Recruit cards carry `capacity`), students see every open posting. HiringRule is gone.

## One active booked meeting per conversation (2026-12-04, supersedes the 3-per-24h limit)
The per-person "3 bookings per rolling 24 h" counter is gone. A conversation holds ONE active booking, shared by client, representative and teammates: Meeting::activeBooking() = scheduled, not ended/cancelled, and either not joined and within LATE_GRACE_MINUTES (60, same grace as upcoming()) of its time, or joined and still inProgress(). MeetingController::store asks MeetingScheduling::refusal($conversation) under a lockForUpdate on the conversation row (concurrent bookings serialize); other conversations never count. ConversationController sends active.canSchedule (messaging/index.tsx hides Schedule while false); `scheduling` is now only {maxDaysAhead: 21}. Cancel (ended_at), the call ending, or the grace passing frees the slot. Reschedule still edits the same row.

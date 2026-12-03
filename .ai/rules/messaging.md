---
paths:
  - 'app/Actions/Messaging/**'
  - app/Http/Controllers/Messaging/ConversationController.php
  - app/Http/Controllers/Messaging/MeetingController.php
  - app/Http/Controllers/Messaging/ConversationMemberController.php
---

# Messaging

## A broadcast must never fail the message it announces
MessageSent is ShouldBroadcastNow, so it goes out on the request rather than through a worker. Reverb is a separate process, and when it is not listening the broadcast throws BroadcastException — after the message has already been committed. The sender got a 500 for a message that had in fact been sent, on every send, edit, remove and react.

So ConversationController never dispatches MessageSent directly. It goes through App\Actions\Messaging\AnnounceMessage, which catches Throwable and logs a warning. The live update is a courtesy on top of a write that already succeeded; the thread's 30-second usePoll backstop covers the gap. Same reasoning as SheerIdStudentVerifier — a service being down must never stop somebody using the platform.

config/broadcasting.php sets connect_timeout on the reverb connection for the same reason: without it a dead socket stalls the send for seconds before the catch is even reached.

`composer run dev` now starts reverb alongside serve, queue and vite. It did not before, which is why this was hit on every ordinary dev boot rather than being a rare production edge case.

There are tests pinning it — MessagingTest registers a deliberately unreachable broadcaster and asserts the message still sends.

## NotifyOfMessage fires once per wake, and its catch hides your bugs
A bell row per message makes the notification centre unreadable after any real exchange, so NotifyOfMessage only sends when the thread was fully read by the other side beforehand — a burst of ten lines is one notification. That answer has to be read BEFORE the message is written (afterwards every thread is unread), which is why ConversationController::send calls wasAlreadyUnread() at the top and passes the boolean down. Both people on the business side share one read marker, so the question is about the side, not the person.

The catch(Throwable) is the same posture as AnnounceMessage — a notification that cannot be written must not turn a delivered message into an error page. It also means a broken payload produces silence rather than a failure: the first version read $message->user (the relation is sender) and did nothing at all, and only the test caught it. Assert on the stored row, never on the absence of an exception.

## A call is running because somebody is in it, not because ended_at is null
Group threads put several people in one call, so a meeting's state comes from meeting_attendees: Meeting::inProgress() = started, not ended, and at least one attendee present (left_at null, last_seen_at within MeetingAttendee::PRESENCE_WINDOW). The call screen beats POST meetings.heartbeat every 20s and sends PATCH meetings.leave on Leave and on pagehide (keepalive fetch). Closed tabs never leave, so ended_at alone would offer dead calls forever.

store() with no scheduled_at JOINS the thread's in-progress meeting (200, no ring) under a lockForUpdate on the conversation. Do not go back to always creating a row: two people pressing Call split the group into two Agora channels. leave() ends the call only when the last person goes (Meeting::markLeft, a conditional update so it ends once) and then sends CallEnded. end() still closes the call for everyone, but the UI never calls it. Every remote track plays into its own RemoteTile; a shared container shows only the first person.

## Group chats are invite-only — except the thread for the build the team is on
conversations.student_team_id only says which team a thread belongs to. It lets nobody read the thread. Access is the thread's student, plus conversation_members rows (checked together with live membership of that team), plus the client's team. Only the team's creator (ownsTeam) may add or remove rows, through ConversationMemberController, and never the thread's student or themselves. adoptStudentTeam() attaches a team only to threads owned by its creator, so a member's own client threads stay private.

The one exception, asked for by the testers on 2026-09-23: the thread for the project the team is actually building. App\Actions\Messaging\SeatTeammatesInProjectChat writes a conversation_members row for every teammate of the student who holds the build, and attaches the team to the thread if it carries none. It runs when a student joins a team that is already building (JoinTeam) and when a client takes the lead on (RespondToApplication, RespondToInvitation); migration 2026_09_23_090500 wrote the rows for teams that were already building. A teammate is tied to that project and answers for its deadlines, so leaving them out of the conversation with the client left them working blind — and yes, that means a latecomer reads what was said before they joined.

Every other thread stays the creator's to share: a business that invited them to a posting they never took is not the team's work. Do not widen this to "every team member shares every thread".

Invited teammates are on the student side (Conversation::sideFor): they share student_read_message_id, see the business name as the title, and their messages notify the client. Treating them as the client used to clear the client's unread badge. Eager-load 'members' wherever sideFor/isUnreadFor runs over many threads (inbox list, HandleInertiaRequests unreadMessages). Migration 2026_09_16_180648 wrote everyone already on an attached team into conversation_members, so no one lost an existing chat. The old messages.form-group route and TeamJoinedConversation are gone; PresentNotification keeps the 'conversation.team_joined' arm so old rows still render.

## Removing a message is two different things, and only one of them broadcasts
`remove()` writes `messages.removed_at`: the sender takes a line back from everybody, the row stays and says "Message removed", and it broadcasts. `hide()` writes a `message_hides` row: one viewer stops being sent one line, nothing changes for anybody else, so it must NOT broadcast and is open to either side of the thread on anyone's message.

The index filters with `->reject(fn ($m) => $m->isHiddenFor($user))` — a hidden message is never sent, rather than sent and hidden in the browser. `isHiddenFor()` reads the loaded relation, so `messages.hides` has to be in the eager load beside `messages.reactions`, or it is a query per bubble.

Replies: `messages.reply_to_message_id` is self-referencing and `nullOnDelete`, and SendMessageRequest scopes the id to the thread with `Rule::exists(...)->where('conversation_id', ...)`. Drop that scope and a reply can quote a line out of a conversation the sender is not in — there is a test pinning it.

## A call runs in a window of its own (messaging/call)
Since 2026-10-02 Messenger no longer renders VideoCall in the page. Start, Join and the ringing card's Answer open GET meetings.window (MeetingController::window → Inertia page messaging/call, no layout — app.tsx returns null for it) through lib/call-window.ts. It must run straight from the click or the browser blocks it: startCall opens a blank window first, then points it at the meeting once meetings.store answers. A blocked window toasts "Please allow pop-ups to open the call window." and is never silent.

The call page owns what the in-page screen did: POST meetings.token to join, a 20 s heartbeat (410 = ended for everyone → close), PATCH leave on Leave and on pagehide (keepalive), so closing or refreshing the window says goodbye. VideoCall's hangUpWhenAlone hangs up once the last other person leaves, and the window then closes itself and postMessages CALL_WINDOW_CLOSED to Messenger, which re-reads `active`. The ?join= path on messages still works but cannot open a window without a click, so it may only toast.

## Nobody chats until both sides have accepted each other
A thread opens with the introduction (a client's invitation, or Message on an application) so it is in both inboxes, but Conversation::isOpenForChat() keeps it read-only until the application behind it (project_id + user_id) is Accepted: by the student for an invitation, by the client for an application. ConversationController::send (422 on 'body' with chatLockReason), react (403) and MeetingController::store (403) all check it; the index sends active.chatLock and messaging/index.tsx swaps the composer, Call/Schedule and react/reply for that line. RespondToInvitation now also firstOrCreates the thread, like RespondToApplication. Test fixtures that chat must use an Accepted application (owner's rule, 2026-10-04).

## The chat badge counts messages and is refreshed over the account's own channel
unreadMessages (HandleInertiaRequests) is Conversation::unreadMessageCountFor(): messages past the side's read marker, not the reader's own, not removed, not hidden, in visibleTo threads — one query for all threads. The header prints it (99+ past 99, resources/js/lib/unread-badge.ts). AnnounceUnreadChange broadcasts App\Events\UnreadMessagesChanged on private App.Models.User.{id}: send and remove go to the other participants, index() only when markReadFor actually moved the marker (to everyone sharing it, sharingReadMarkerWith). client-layout's UnreadMessagesListener reloads only ['unreadMessages']; never put a count in the event payload, it differs per reader.

## Completed projects archive their thread; meetings reschedule in place
CompleteProject calls Conversation::archiveForCompletedProject (project_id + the completed agreements' application user_ids) → conversations.archived_at. Archived = isOpenForChat false, chatLockReason says archived, inbox sorts it after active threads (stable sort), history stays readable. Migration 2026_12_02_005714 backfilled completed projects. PATCH meetings.reschedule updates the same meeting's scheduled_at (only while scheduled and not started/ended, thread open for chat, OpenMeetingRequest's window), re-announces via AnnounceMeeting (MeetingScheduled) and bells the others with Messaging\MeetingRescheduled ('meeting.rescheduled'). Dates here are CarbonImmutable — type them CarbonInterface, never Illuminate\Support\Carbon.

## Cancelled meetings: cancelled_at + ended_at, listed as Cancelled (2026-12-03)
PATCH meetings.cancel (any participant, only a booked call not started/ended) stamps cancelled_at, cancelled_by AND ended_at — ended_at is what makes upcoming(), isJoinable(), token (410) and reschedule treat it as over, so keep setting both. AnnounceMeeting broadcasts App\Events\MeetingCancelled ('.meeting.cancelled' on the thread channel) for a cancelled meeting, and it bells the others with Notifications\Messaging\MeetingCancelled ('meeting.cancelled'). Conversation::archiveForCompletedProject calls Meeting::cancelBookedOn (cancelled_by null = cancelled because the project was completed); migration 2026_12_03_013132 backfilled archived threads. Since the owner's correction of 2026-12-03 a cancelled call is NOT listed on the thread (meetings = upcoming() only): messaging/index.tsx shows a notice in the conversation for exactly CANCEL_NOTICE_MS (3000 ms) — to the canceller after the PATCH, to everyone else from the broadcast (skipping their own) — held in page state only, never a message row.

## Booking limit: 3 per rolling 24-hour scheduling period, read from the meetings table (2026-12-03)
App\Support\MeetingScheduling holds the scheduler's limits. periodFor() walks the person's own bookings (created_by, scheduled_at not null, by created_at): a period starts at a booking made ≥24 h after the current period's start and lasts 24 h from it — never a midnight reset. MeetingController::store refuses the 4th booking in a period (ValidationException on scheduled_at, under a lock on the user row). Cancelled bookings still count; rescheduling and instant calls (no scheduled_at) never do. No new table or column: nothing in the browser can reset it. ConversationController shares 'scheduling' (forScreen) for the form; the thread's usePoll re-reads it.

## SUPERSEDED: "Booking limit: 3 per rolling 24-hour scheduling period" (2026-12-04)
The per-person 3-per-24h counter above was removed on 2026-12-04. Booking is now one active scheduled meeting per conversation, checked in store() by MeetingScheduling::refusal($conversation) under a lock on the conversation row — see .ai/rules/support.md (Meeting::activeBooking, active.canSchedule).

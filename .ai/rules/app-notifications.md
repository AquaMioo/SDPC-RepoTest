---
paths:
  - 'app/Notifications/**'
---

# App Notifications

## Not every notification may be ShouldQueue, and database is not always a channel
Two traps in this directory.

Queueing: most notifications here are ShouldQueue, and there is no queue worker on Railway — 52 of them sat unsent in the jobs table before anyone noticed. Anything a person is waiting on must NOT be ShouldQueue. EmailOneTimePassword and Messaging\NewMessage are both deliberately unqueued and say so in their docblocks; a signup that looks broken, or a chat that only tells you about a message once a worker gets round to it, is worse than the row costing a millisecond inline.

Channels: an invitation is addressed to an email, not to an account. Teams\TeamInvitation goes out over Notification::route('mail', ...) when the invitee has not registered, and an AnonymousNotifiable has nowhere to store a database row — so its via() returns ['mail','database'] only for a real User. TeamInvitationController looks the address up and notifies the account when one exists. Tests pin both halves.

## Every OTP purpose needs its own subject and reason in EmailOneTimePassword
EmailOneTimePassword::subject() and reason() are match expressions with no default. Notification::fake() never builds the email, so a OneTimePasswordPurpose case missing from them passes every feature test and throws only when a code is really mailed. SchoolEmail shipped that way (fixed 2026-09-20). When adding a purpose, add both lines; RegistrationOtpTest::test_every_purpose_renders_an_email renders every case.

## A removal vote notifies once, and its rows are rewritten with the outcome
Teams\RemovalVoteStarted (database only, not queued) goes to every member with a say except the one who opened the vote, and only when the vote opens. RemovalVoteStarted::conclude() rewrites those same rows with outcome passed / rejected / left (and new_leader_name), marking them unread for everyone but the person who ended it — never a second notification. PresentNotification's 'team.removal_vote' arm links an open vote to route('teams.index').'#team-votes', the Team page panel that every member (not only the leader) votes from.

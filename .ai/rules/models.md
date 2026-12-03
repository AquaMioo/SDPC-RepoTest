---
paths:
  - app/Models/Conversation.php
  - app/Models/Agreement.php
  - app/Models/User.php
---

# Models

## Track read state by message id, never by timestamp
Laravel stores datetimes to the second, so a reply landing in the same second as the other side's last read compares equal and reads as "already seen" — the thread silently shows no unread. Conversation keeps client_read_message_id / student_read_message_id instead, and isUnreadFor() compares ids plus checks the sender. Do not "simplify" these back to timestamps; there is a frozen-clock test pinning the exact failure.

## agreements is unique on (application_id, version), not application_id
One application can hold several agreement rows — one per negotiated version. Application::agreement() is a HasOne with latestOfMany('version'); Application::agreements() returns every version.

Do not "tidy" this into a unique index on application_id alone. The whole change-request design depends on old versions surviving alongside the current one: the superseded row keeps the signatures that were actually given against the terms that were actually on the table.

## progress() is Granular Task Completion: verified tasks over all tasks outside Turnover
Since Project Management, Agreement::progress() counts agreement_tasks the client has **verified** over every task in every phase except Turnover (Agreement::progressPhases, since 2026-10-03) — not approved milestones any more. taskCount()/verifiedTaskCount() leave Turnover out too, so the "x of y tasks verified" beside every ring does. A task the student checked off (submitted) counts for nothing until the client verifies it, and no tasks is 0%, never a division by zero. SummariseProgress computes the same figure plus per-phase shares, current phase and next milestone; the page and both dashboards read it, so they cannot disagree. Every ring says "x of y tasks verified" beside the number.

The milestone status is derived from its tasks by SyncPhaseStatus (all verified → Approved, reopened when a task is added), so the calendar, contract screen and ledger keep working off status. Do not let anybody set a percentage or a task's Verified state except the client through AgreementTaskController::verify, and do not reintroduce a per-status percentage — the old 40%/80% scores were nobody's measurement.

## GCash numbers are encrypted, hidden, and only ever leave the server masked
users.gcash_number (and addenda.client/student_gcash_number snapshots) use the `encrypted` cast and are in #[Hidden] — auth.user is shared to every Inertia page, so forgetting Hidden leaks the number everywhere. Every screen, including the owner's own Settings card, the addendum, its printable copy and the transaction records, gets App\Support\GcashNumber::mask() (09******297); the full number is never sent to the browser after it is saved. Registered in Settings → Billing & Payment (billing.edit, its own settings page since 2026-10-20, no longer on Account; gcash.update / gcash.destroy, clients and students only; GcashNumber::normalize accepts spaces, dashes and +63). Tests assert the raw number is absent from responses.

## Teammate access follows the build team; current representative vs signer
agreements.student_team_id is the team that built it (set on create from the signer's studentTeam). Teammate access = Agreement::hasTeammate / scope sharedWithTeammate: member of that team, and for a Completed one only if their team_members.created_at <= completed_at. Never go back to "shares any team with the signer" — a student's next team then saw all their old contracts (spec 2.2). agreements.representative_id is set only after signing (RepresentativeAppeal after_signing); student_id + signatures stay the original signer. Student-side actions (partyFor in AgreementPolicy/AddendumPolicy/AgreementController, ContractRequestPolicy::decide, signature controller, UpdateMilestoneRequest) use currentRepresentativeId(); Addendum::studentRepresentative() is the current representative, but a signed addendum prints student_signed_name. Before signing a granted appeal sets student_id to the replacement (or supersedes via SupersedeAgreement::forNewRepresentative when a signature exists). authorSide is decided by client-team membership, not student_id.

## project() relations include deleted postings; live-only queries say withoutTrashed()
Agreement::project(), Application::project() and Conversation::project() are ->withTrashed(): a posting soft-deleted by its client or removed by an admin still has applications/agreements/threads pointing at it, and reading its title used to 500 the students' Agreements, Project Management and applications screens (demo 2026-11-07). Every whereHas('project', …) that means "a live posting" therefore calls ->withoutTrashed() itself: User::holdsProjectInHand/projectHolderIds, StudentTier::activeProjects, SeatTeammatesInProjectChat, ClientDashboardController, RecruitController::openThreads, StudentProfileController, and Conversation::visibleTo's client arm — so a deleted posting frees its students and stays off client lists as before. Add the same to any new filter. Tests: tests/Feature/Client/DeletedPostingTest.

## visibleTo never hides a thread whose own application is Accepted (2026-12-04)
The "a contract elsewhere closes the other threads" exclusions in Conversation::visibleTo now apply only to threads whose application (project_id + user_id) is NOT Accepted. With multi-project tiers an Active MOA on project A was hiding the accepted project-B thread (Draft MOA) from both sides — seen on demo.sdpc.tech. Accepted = visible in both inboxes, MOA signed or not; chat opening is still isOpenForChat. Test fixtures for "passed-over" threads must use a Pending application (MessagingTest::shoppingThread).

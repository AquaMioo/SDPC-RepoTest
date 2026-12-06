---
paths:
  - app/Http/Controllers/Client/StudentProfileController.php
  - app/Http/Controllers/Client/RecruitController.php
  - app/Http/Controllers/Client/ProjectController.php
  - app/Http/Controllers/Client/ProjectApplicationController.php
---

# Client

## An invitation is what makes a student messageable
Recruit → student profile → invite → message is the client-initiated path, and it only works in that order. Conversations require an applications row, so the invite (source=invited) is the introduction that unlocks messaging; calling messages.store before it 403s by design. The profile screen passes invitableProjects (the team's postings the student is not already on) and canInvite, so it never shows a dead invite button — and since 2026-12-03 no invite at all while the student's own application waits on this business (see below).

## Match my project lists only the business's Open/Active projects
matchableProjects (and contextProject for ?project=) is Project::forTeam(currentTeam)->active() — Open or In progress only. An archived, completed, draft, closed or another business's slug resolves to null, so the page falls back to unranked instead of matching it. BriefDialog takes optional `projects`; picking one sends project=<slug> and clears idea_title/idea_description (and vice versa). The search box placeholder is "Search Students" (MatchMyProjectTest pins it by reading recruit.tsx).

## An applicant is answered, not invited; the client view shows education and languages (2026-12-03)
pendingApplications = the student's own (source Applied) Pending/Shortlisted applications to this business (Application::awaitsClientDecision). While any exists, client/students/show.tsx replaces the Invite panel with Accept/Reject for them (applications.update, red styles from lib/application-review.ts, shared with the applicants screen), and InviteStudentRequest refuses inviting that student to ANY of the business's postings. Message buttons on that screen show only for Accepted links. The applicants screen has Accept/Reject only — no Shortlist or Message (the backend still accepts 'shortlisted' for old rows). The payload carries student.educations and student.languages from the student's own profile.

## Archived postings: editable, stay archived, Unarchive restores (2026-12-04)
ProjectPolicy::update allows Archived; SaveProject keeps an Archived posting Archived (and its published_at) whatever status the edit form sends. PATCH projects.unarchive (ProjectPolicy::unarchive): published_at null → Draft, else SaveProject::resolveStatus(PendingReview) (Open while auto-approve) with applications_open = true; refused with an error toast if UniquePostingTitle finds a live posting with the same title. Archived postings stay off Get Client (publiclyVisible), and InviteStudentRequest + RespondToInvitation::accept refuse them server-side. toDetail sends isArchived.

## One pending invitation per posting; invitations expire after 72 hours (2026-12-06)
A posting holds ONE pending client invitation at a time (Application::pendingInvitations = source Invited, Pending/Shortlisted, created_at within INVITATION_LIFETIME_HOURS = 72). ProjectApplicationController::invite checks it inside DB::transaction after lockForUpdate on the project row (422 on user_id), so double clicks/direct requests cannot both pass. Applications (source Applied) never count. It frees when the student declines (Withdrawn), the client cancels (Rejected) or it expires. routes/console.php marks lapsedInvitations ApplicationStatus::Expired every minute with Schedule::call (in-process, NOT Schedule::command: a command runs as a `php artisan` subprocess, which tests calling schedule:run would spawn outside the test DB). RespondToInvitation::accept also marks and refuses a lapsed invitation (Application::hasLapsed) for the minute before the scheduler runs; an already Expired one is 403 via ApplicationPolicy. StudentProfileController sends invitableProjects[].pendingInvitee; client/students/show.tsx disables those options and the Send button.

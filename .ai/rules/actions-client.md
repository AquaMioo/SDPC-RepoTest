---
paths:
  - app/Actions/Client/RespondToApplication.php
  - app/Actions/Client/UpdateClientProfile.php
---

# Actions Client

## A student runs as many projects as their tier allows — and so do their teammates
Since 2026-11-28 the cap is App\Support\StudentTier (Tier I: 1 active project, Tier II: 3), counted over the student AND their team (see .ai/rules/support.md). Three doors into work are guarded, each inside its transaction after StudentTier::lockFor so two acceptances cannot both see the last slot: ProjectBoardController::apply() (student applies), RespondToApplication::handle() (client accepts — the moment work starts, so it matters most) and RespondToInvitation::accept() (student accepts an invitation). InviteStudentRequest refuses inviting a student at capacity.

User::isLockedToProject() now only means "tied to some build" (themselves or a teammate holds one): it keeps a team together (JoinTeam::refusal, TeamPolicy::leave via Team::isBuilding), not a capacity gate. holdsProjectInHand() stays for "is this the signer?" (User::projectHolder). The props are still named `holdsProjectInHand` (board, project detail) and `isTaken` (client's student profile) but are fed by StudentTier::isAtCapacity(). Recruit lists students at capacity too, with a `capacity` tag.

App\Actions\Student\CloseOtherInvitations closes (Withdrawn) the student's other open invitations only once they are AT capacity, emailing and bell-notifying each business that sent one (Client\InvitationClosed, deliberately not queued). Shortlisting a busy applicant is still allowed.

Screens with an apply affordance receive the `holdsProjectInHand` prop and the `tier` summary so the form is hidden with a reason rather than failing on submit.

## Never reset a client's verification_status — nothing can grant it back
A business is verified exactly once, in App\Actions\Fortify\CreateNewUser at registration. No admin screen, action or service can set VerificationStatus::Verified on a client profile afterwards — permit review was removed (see .ai/rules/admin.md).

So any code that moves a client to Pending is a one-way door. UpdateClientProfile used to do exactly that on permit upload: the client lost posting, hiring, inviting and testimonials via EnsureAccountIsVerified, and dropped off ClientDirectoryController's list, permanently. The profile screen was actively inviting it ("Upload your business permit for an administrator to review").

The permit upload is gone from the business profile screen and from UpdateClientProfileRequest. permit_path and stored files are left in place for whenever review returns. permit_path is also out of ClientProfile::COMPLETION_FIELDS — nothing can fill it, so it capped the meter below 100.

If permit review ever comes back, restore the admin queue FIRST, then the downgrade. There is a test: test_saving_the_profile_never_costs_a_client_their_verification.

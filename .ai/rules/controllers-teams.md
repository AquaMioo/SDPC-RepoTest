---
paths:
  - 'app/Http/Controllers/Teams/**'
---

# Controllers Teams

## A team invitation needs a real student account, and each role has one holder
CreateTeamInvitationRequest validates the address with App\Rules\RegisteredStudent: it must belong to an existing account whose role is Student (matched case-insensitively). Invitations used to go out to any address — a lead who mistyped one was told "Invitation sent" and waited on somebody who was never coming (testers, 2026-09-23). TeamInvitationController::store therefore always has an invitee to notify; the AnonymousNotifiable arm of Teams\TeamInvitation::via() is kept for old rows and direct sends, not for this path.

App\Rules\UnclaimedTeamRole guards every door that hands a team role (StudentTeamRole, in team_role) out — inviting (CreateTeamInvitationRequest), re-assigning (UpdateTeamMemberRequest, which passes the member's id so their own role is not a clash) and the batch invite (BatchAddTeamMembersRequest). It reads Team::takenRoles(), which counts members plus invitations still pending and unexpired, because a promised seat carries its role; the unique (team_id, team_role) index backs it up. Only Programmer, System Analyst and Quality Assurance Specialist are handed out; Project Manager moves only by transfer (teams.manager.transfer). The edit screen gets `takenRoles`, `availableRoles`, `isProjectManager` and `batchInviteSlots`.

In tests, invite a real `User::factory()->student()` and give each invitation a different StudentTeamRole, or the request refuses it. A factory student owns their own team as its Project Manager (UserFactory mirrors CreateTeam); attach other members as ['role' => 'member', 'team_role' => ...].

## Order team rosters explicitly
The unique (team_id, team_role) index lets the database answer `where team_id = ?` in index order — unassigned members (NULL team_role) first, the Project Manager later. Any roster where order matters must say orderBy('team_members.id') (TeamController::edit does; AvatarEverywhereTest caught it).

## Add Teammates may invite unregistered addresses (2026-12-04)
"A team invitation needs a real student account" (RegisteredStudent) still holds for the old teams.invitations.store endpoint, which no screen calls any more. Add Teammates (TeamMemberController::batchStore) invites registered students AND unregistered school emails (SchoolEmailAddress + NotDisposableEmail, Tier I only); the latter are mailed a signed sign-up link. See .ai/rules/teams.md and .ai/rules/auth.md.

---
paths:
  - app/Policies/ProjectPolicy.php
  - app/Policies/AgreementPolicy.php
---

# Policies

## A client team posts as many projects as it likes (since 2026-11-28)
The one-unfinished-posting cap is gone: ProjectPolicy::create() only asks for the ManageProjects permission, and a client may run several projects, MOAs and Project Management workspaces at once. Duplicate postings are stopped by validation instead — see .ai/rules/rules.md (UniquePostingTitle). Anything that mints a posting still routes through this policy; screens that link to projects.create pass `canCreate` / `canPostProject` (client board, client dashboard) and hide the button for an account without the permission, because the policy answers with a bare 403.

## Teammates read the signed contract, and appear on both Project team panels
AgreementPolicy::view now passes for the signing student's teammates when the agreement is Active or Completed — they build what it describes, so they read the scope, dates and terms. Drafts (Draft / AwaitingSignatures) stay between the two people whose names go on it, and update/sign/requestChanges each ask partyFor() separately, so widening view() grants nothing else. AgreementController::visibleTo mirrors it for the list, and the row's `counterparty` is decided by which side the reader sits on (belongsToTeam), not by whether they signed. PresentAgreement sends party null for them; signature-form.tsx says so rather than offering to record a signature.

Both "Project team" panels read the same group: ClientDashboardController::projectTeam and BuildStudentDashboard both add User::teammates() — the other members of the accepted student's team (by membership, not ownership), each carrying their membership in `pivot` for the team role label (Membership::jobTitle) — to the accepted applicants. With several projects running, the client panel's rows carry `projects` (slugs) and the screen filters to the selected one; the student dashboard sends `projects` (a list). Before this an invited member was invisible on both dashboards (testers, 2026-09-23).

## The student side of a contract is found by membership, not ownership
Because the Project Manager role (and team ownership) can be transferred mid-build, Agreement::studentSide, AgreementPolicy/AddendumPolicy isStudentsTeammate, AgreementController::visibleTo, ProjectManagementController::scopeToViewer, User::teammates (via User::studentTeam) and SeatTeammatesInProjectChat all find the signer's teammates through team membership, never through who owns the team. agreements.student_id stays the student who signed (the MOA's Contract Administrator as signed); a transfer changes no agreement row.

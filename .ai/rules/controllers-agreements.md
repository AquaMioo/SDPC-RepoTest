---
paths:
  - 'app/Http/Controllers/Agreements/**'
---

# Controllers Agreements

## Milestone positions: never write a position somebody else still holds
agreement_milestones is unique on (agreement_id, position). The client's form no longer reorders, adds or drops phases (AgreementController::scheduleMilestones writes dates only), and Section VII services are requirement rows, not phases, so nothing renumbers phases today. Any new code that renumbers must free a position before something claims it.

Both route models must be declared on AgreementMilestoneController::update, in URL order: (Request, Team $currentTeam, Agreement $agreement, AgreementMilestone $milestone). Omit $agreement and Laravel fills positionally, putting the agreement id into $milestone as a string.

Do not reach for ->scopeBindings() on that route. It would also scope {agreement} under {current_team}, and for a student the current team is their own personal team, never the business the contract is with. The controller checks $milestone->agreement_id === $agreement->id instead.

## Project Management: student writes, client verifies, both need an active agreement
ProjectManagementController serves one screen for both roles (replaces student Workflow and client Project Process; the old student.workflow/student.process URLs redirect). A client, or a Tier II student, can run several builds at once: ?agreement= picks the workspace from the viewer's visible agreements (an id outside that set falls back to the newest active one), and every action under it is bound to that agreement's id. AgreementPolicy decides: viewProgress (parties + the signing student's teammates), manageTasks (the signing student AND the members of the signer's team, found by membership so a Project Manager transfer changes nothing — see .ai/rules/policies.md), verifyTasks (only the client team), complete (the client with ManageProjects). All of them require AgreementStatus::Active, so nothing works before both signatures — except viewProgress, which also allows Completed so the finished project stays readable (the screen shows a read-only banner and a Completed list).

AgreementTaskController guards moves by the task's current status, not just the actor: edit/delete only Open, verify/send-back only Submitted, verified is final. Refusals are ValidationException on 'task' so the screen can say why. Every action checks the task/phase belongs to the URL's agreement (404).

Timeline drags write planned_starts_on/planned_ends_on only — starts_on/ends_on are signed terms. Proof files live on the public disk under task-proofs/ (NOT linked in config/filesystems.php) and are served only through agreements.tasks.proof. Change requests only exist before signing, so tasks never need carrying across versions.

## Two views of the MOA: the blank template (PDF) and the finished copy (printable page)
agreements.memorandum (AgreementController::memorandum) downloads the blank form for the agreement's wording, AgreementTemplate::blankForm(): resources/documents/sdpc-memorandum-of-agreement.pdf for the SDPC memorandum, memorandum-of-agreement.pdf for the earlier one, 404 for Clauses. It is named "<reference> Memorandum of Agreement.pdf" and sits behind Gate 'view'; don't move the files under public/, the route is what limits them to the parties.

The finished copy is agreements.printable (AgreementController::printable, SDPC template only): Inertia page agreements/printable with no layout (app.tsx), drawing the same MemorandumDocument component the contract screen edits, so what is added on screen is exactly what prints. The browser prints it or saves it as a PDF; no PDF package is installed (barryvdh/laravel-dompdf would need the owner's approval). Print CSS in app.css: @page moa (A4, "SDPC MOA" / page number footer), sections IV-X on a new sheet, .no-print hides controls and the "add more here" prompts, so an optional section nobody added to prints with no placeholder.

## Extension tasks' proof is locked from the client until the addendum is fully paid
Tasks with addendum_id are the extension's work (Addendum Section VI asset lock). AgreementTask::isProofLockedFromClient() is true until the addendum is Completed (Milestone 2 paid). ProjectManagementController::presentTask sends the client proofHref/proofUrl/proofName null with proofLocked true, and AgreementTaskController::proof 403s anyone on the client's team; the student side always sees its files. The client may still verify or reject from the demonstration. The addendum's printable copy (agreements/addendum-printable) and records page (agreements/addendum-records) are layout-less like agreements/printable, and the blank SDPC_Addendum.pdf lives in resources/documents/sdpc-addendum.pdf behind agreements.addenda.template.

## MoA and addendum signatures are the account's name, never a typed one
Since 2026-11-30 SignAgreementRequest and SignAddendumRequest have no signed_name rule; AgreementSignatureController and AddendumSignatureController pass $user->name to SignAgreement/SignAddendum, so a posted signed_name is ignored and nobody signs as somebody else. The forms show the account name read-only ("Signing as"). SignAgreement/SignAddendum still report refusals under the 'signed_name' key, so the forms keep an error line for it. Signed rows keep the name as it was at signing.

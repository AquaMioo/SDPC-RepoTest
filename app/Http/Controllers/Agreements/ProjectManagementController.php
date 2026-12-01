<?php

namespace App\Http\Controllers\Agreements;

use App\Actions\Agreements\PresentContractRequest;
use App\Actions\Agreements\SummariseProgress;
use App\Actions\Student\ListStudentApplications;
use App\Enums\AddendumPaymentStatus;
use App\Enums\AgreementStatus;
use App\Enums\ContractRequestType;
use App\Enums\DeadlineRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\Addendum;
use App\Models\Agreement;
use App\Models\AgreementMilestone;
use App\Models\AgreementTask;
use App\Models\DeadlineChangeRequest;
use App\Models\Team;
use App\Models\User;
use App\Support\StudentTier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Project Management" — one screen for both sides of a signed agreement.
 *
 * Replaces the student's Workflow and the client's Project Process tabs. The
 * student writes each phase's checklist, checks tasks off with proof and plans
 * the timeline; the client reads all of it and verifies tasks. Progress is the
 * share of tasks the client verified, computed by SummariseProgress — never a
 * number anybody types in.
 *
 * Only available once the two sides are collaborating: the agreement has both
 * signatures and is active. Until then the tab is still there but the page is
 * locked and says why, and every write behind it refuses too (AgreementPolicy).
 *
 * Which side the viewer is on comes from their role, and which agreements they
 * can see from the team in the URL: for a client, the business's; for a
 * student, their own and — when they are on a teammate's team — the one that
 * teammate signed, which they work on too (AgreementPolicy::manageTasks).
 */
class ProjectManagementController extends Controller
{
    public function __construct(
        private readonly SummariseProgress $summariseProgress,
        private readonly ListStudentApplications $listStudentApplications,
        private readonly PresentContractRequest $presentContractRequest,
    ) {}

    /**
     * Show the project management screen.
     */
    public function __invoke(Request $request, Team $currentTeam): Response
    {
        $user = $request->user();
        $isStudentSide = $user->isStudent();

        $agreements = $this->visibleAgreements($user, $currentTeam, $isStudentSide, AgreementStatus::Active);

        /* Finished builds, kept readable as the record of what was delivered. */
        $completed = $this->visibleAgreements($user, $currentTeam, $isStudentSide, AgreementStatus::Completed);

        /*
         * A client can be running more than one build at once — one agreement
         * per student taken on — so the screen can be pointed at any of them,
         * or at a completed one. An id that is not in the visible set falls
         * back to the newest active one rather than opening somebody else's.
         */
        $selected = $agreements->firstWhere('id', $request->integer('agreement'))
            ?? $completed->firstWhere('id', $request->integer('agreement'))
            ?? $agreements->first();

        return Inertia::render('project-management/index', [
            'side' => $isStudentSide ? 'student' : 'client',
            'agreements' => $agreements
                ->map(fn (Agreement $agreement): array => [
                    'id' => $agreement->id,
                    'reference' => $agreement->reference,
                    'projectTitle' => $agreement->project->title,
                    'counterpart' => $this->counterpart($agreement, $isStudentSide),
                ])
                ->values()
                ->all(),
            'agreement' => $selected === null ? null : $this->present($selected, $isStudentSide),
            'completedAgreements' => $completed
                ->map(fn (Agreement $agreement): array => [
                    'id' => $agreement->id,
                    'reference' => $agreement->reference,
                    'projectTitle' => $agreement->project->title,
                    'counterpart' => $this->counterpart($agreement, $isStudentSide),
                    'completedOn' => $agreement->completed_at?->format('j M Y'),
                ])
                ->values()
                ->all(),
            'can' => [
                'manage' => $selected !== null && Gate::allows('manageTasks', $selected),
                'verify' => $selected !== null && Gate::allows('verifyTasks', $selected),
                'complete' => $selected !== null && Gate::allows('complete', $selected),
            ],
            /*
             * Every project slot the student's tier allows is in use, their
             * own or their team's (StudentTier). The screen then hides the
             * applications list and every "find more work" way out; a Tier II
             * student with a slot left keeps them.
             */
            'isLocked' => $isStudentSide && StudentTier::isAtCapacity($user),
            /*
             * Where the locked page points: the agreement still being
             * negotiated, if there is one, so "sign it to unlock this" is one
             * click away.
             */
            'pendingAgreementId' => $selected === null
                ? $this->pendingAgreementId($user, $currentTeam, $isStudentSide)
                : null,
            'applications' => $isStudentSide ? $this->listStudentApplications->handle($user) : [],
        ]);
    }

    /**
     * The agreements in the given status this viewer may open here, newest first.
     *
     * @return Collection<int, Agreement>
     */
    protected function visibleAgreements(User $user, Team $currentTeam, bool $isStudentSide, AgreementStatus $status): Collection
    {
        return $this->scopeToViewer(Agreement::query()->where('status', $status), $user, $currentTeam, $isStudentSide)
            ->with([
                'project.team.clientProfile',
                'student',
                'representative',
                'milestones.tasks.verifier',
                'milestones.tasks.addendum',
                'addenda.payments',
                'addenda.tasks',
                'milestones.tasks.deadlineRequests.requester',
                'milestones.deadlineRequests.requester',
            ])
            ->latest($status === AgreementStatus::Completed ? 'completed_at' : 'activated_at')
            ->latest('id')
            ->get()
            ->filter(fn (Agreement $agreement): bool => Gate::forUser($user)->allows('viewProgress', $agreement))
            ->values();
    }

    /**
     * The newest agreement still waiting on signatures, for the locked page.
     */
    protected function pendingAgreementId(User $user, Team $currentTeam, bool $isStudentSide): ?int
    {
        $pending = $this->scopeToViewer(Agreement::query()->standing(), $user, $currentTeam, $isStudentSide)
            ->latest('id')
            ->first();

        return $pending !== null && Gate::forUser($user)->allows('view', $pending) ? $pending->id : null;
    }

    /**
     * Narrow an agreement query to the viewer's side of the platform.
     *
     * @param  Builder<Agreement>  $query
     * @return Builder<Agreement>
     */
    protected function scopeToViewer(Builder $query, User $user, Team $currentTeam, bool $isStudentSide): Builder
    {
        if (! $isStudentSide) {
            return $query->where('team_id', $currentTeam->id);
        }

        /*
         * The student's own, plus the builds of the team in the URL: what the
         * team built is the team's work, and a Project Manager transfer must
         * not take it off anybody's screen. The team that BUILT it
         * (student_team_id), not whichever team the signer is on now — a team
         * a student joins later sees none of their earlier projects, and
         * viewProgress (Agreement::hasTeammate) drops a completed one the
         * viewer joined the team after (spec 2026-12-02).
         */
        return $query->where(fn (Builder $mine) => $mine
            ->where('student_id', $user->id)
            ->orWhere('representative_id', $user->id)
            ->orWhere('student_team_id', $currentTeam->id));
    }

    /**
     * Shape one agreement for the screen.
     *
     * @return array<string, mixed>
     */
    protected function present(Agreement $agreement, bool $isStudentSide): array
    {
        $summary = $this->summariseProgress->handle($agreement);

        $phaseSummaries = collect($summary['phases'])->keyBy('id');

        return [
            'id' => $agreement->id,
            'reference' => $agreement->reference,
            'projectTitle' => $agreement->project->title,
            'counterpart' => $this->counterpart($agreement, $isStudentSide),
            /* Who represents the team now: the signer, or the replacement the client approved. */
            'studentName' => $agreement->currentRepresentative()->name,
            'isCompleted' => $agreement->status === AgreementStatus::Completed,
            'completedOn' => $agreement->completed_at?->format('j M Y'),
            'startsOn' => $agreement->starts_on?->toDateString(),
            'endsOn' => $agreement->ends_on?->toDateString(),
            'summary' => collect($summary)->except('phases')->all(),
            /*
             * The end of Turnover. It only moves through an ask the client
             * approves, so the screen shows the one waiting, if there is one.
             */
            'finalDeadline' => $agreement->finalDeadline()?->toDateString(),
            'finalDeadlineRequest' => $this->presentRequest(
                $agreement->turnoverPhase()?->deadlineRequests->first(),
            ),
            'extension' => $this->presentExtension($agreement, $summary['progress'], $isStudentSide),
            /*
             * Ending the build early takes both sides (owner, 2026-10-18): the
             * request waiting for an answer, and whether this viewer may ask.
             */
            'termination' => $this->presentContractRequest->handle(
                $agreement->contractRequests()->pending()->where('type', ContractRequestType::Termination)->with('requester')->first(),
                request()->user(),
            ),
            'canRequestTermination' => Gate::allows('terminate', $agreement),
            'phases' => $agreement->milestones
                ->map(fn (AgreementMilestone $milestone): array => [
                    'id' => $milestone->id,
                    'position' => $milestone->position,
                    'title' => $milestone->title,
                    'isTurnover' => $agreement->turnoverPhase()?->is($milestone) ?? false,
                    'description' => $milestone->description,
                    /* What was signed, kept as the baseline the plan is measured against. */
                    'agreedStartsOn' => $milestone->starts_on?->toDateString(),
                    'agreedEndsOn' => $milestone->ends_on?->toDateString(),
                    /* The student's working plan, which the timeline draws. */
                    'startsOn' => $milestone->scheduledStartsOn()?->toDateString(),
                    'endsOn' => $milestone->scheduledEndsOn()?->toDateString(),
                    'isRescheduled' => $milestone->planned_starts_on !== null || $milestone->planned_ends_on !== null,
                    'progress' => $phaseSummaries[$milestone->id]['progress'],
                    'verifiedCount' => $phaseSummaries[$milestone->id]['verifiedCount'],
                    'taskCount' => $phaseSummaries[$milestone->id]['taskCount'],
                    'state' => $phaseSummaries[$milestone->id]['state'],
                    'tasks' => $milestone->tasks
                        ->map(fn (AgreementTask $task): array => $this->presentTask($agreement, $task, $isStudentSide))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Shape one task for the screen.
     *
     * @return array<string, mixed>
     */
    protected function presentTask(Agreement $agreement, AgreementTask $task, bool $isStudentSide): array
    {
        /*
         * An extension task's file and link are the extended work itself:
         * the client sees that it was handed in, not what, until the
         * addendum's final balance clears (Section VI).
         */
        $isLocked = ! $isStudentSide && $task->isProofLockedFromClient();

        return [
            'id' => $task->id,
            'position' => $task->position,
            'title' => $task->title,
            'description' => $task->description,
            'dueOn' => $task->due_on?->toDateString(),
            'isOverdue' => $task->isOverdue(),
            /*
             * The newest ask about this deadline: waiting (the client decides,
             * the student may take it back) or the last answer, so a declined
             * extension is not silently forgotten.
             */
            'deadlineRequest' => $this->presentRequest($task->deadlineRequests->first()),
            'status' => $task->status->value,
            'statusLabel' => $task->status->label(),
            'proofNote' => $task->proof_note,
            'proofUrl' => $isLocked ? null : $task->proof_url,
            'proofName' => $isLocked ? null : $task->proof_name,
            'isExtension' => $task->addendum_id !== null,
            'proofLocked' => $isLocked && ($task->proof_path !== null || $task->proof_url !== null),
            /* Through the checked route, never a disk URL. */
            'proofHref' => $isLocked || $task->proof_path === null ? null : route('agreements.tasks.proof', [
                'current_team' => request()->route('current_team'),
                'agreement' => $agreement->id,
                'task' => $task->id,
            ]),
            'reviewNote' => $task->review_note,
            'submittedAt' => $task->submitted_at?->format('j M Y, g:i a'),
            'verifiedAt' => $task->verified_at?->format('j M Y, g:i a'),
            'verifiedBy' => $task->verifier?->name,
        ];
    }

    /**
     * The Project Extension Addendum, as Project Management offers it.
     *
     * The client's "Project extension" button (beside Complete project) works
     * from Addendum::EXTENSION_THRESHOLD% up and while no other extension is
     * open, and never again once an extension was denied (it stays on screen,
     * disabled, saying so); the student side reads the open one as a notice.
     *
     * @return array<string, mixed>
     */
    protected function presentExtension(Agreement $agreement, int $progress, bool $isStudentSide): array
    {
        $open = $agreement->addenda->first(fn (Addendum $addendum): bool => $addendum->status->isOpen());
        $denied = $agreement->hasDeniedExtension();

        return [
            'threshold' => Addendum::EXTENSION_THRESHOLD,
            'progress' => $progress,
            'denied' => $denied,
            'canRequest' => ! $isStudentSide
                && $open === null
                && ! $denied
                && $progress >= Addendum::EXTENSION_THRESHOLD
                && Gate::allows('create', [Addendum::class, $agreement]),
            'open' => $open === null ? null : [
                'id' => $open->id,
                'reference' => $open->reference,
                'status' => $open->status->value,
                'statusLabel' => $open->status->label(),
                'downPaymentPaid' => $open->payment(1)?->status === AddendumPaymentStatus::Paid,
                /* The extended work is all handed in, so the final balance is due (the popups read these). */
                'workHandedIn' => $open->isWorkHandedIn(),
                'finalPaid' => $open->payment(2)?->status === AddendumPaymentStatus::Paid,
                'url' => route('agreements.addenda.show', [
                    'current_team' => request()->route('current_team'),
                    'agreement' => $agreement->id,
                    'addendum' => $open->id,
                ]),
            ],
        ];
    }

    /**
     * Shape one ask to move a deadline, or nothing.
     *
     * Only an ask still waiting, or the answer to the latest one; a withdrawn
     * ask is the student changing their mind and says nothing to either side.
     *
     * @return array<string, mixed>|null
     */
    protected function presentRequest(?DeadlineChangeRequest $request): ?array
    {
        if ($request === null || $request->status === DeadlineRequestStatus::Withdrawn) {
            return null;
        }

        return [
            'id' => $request->id,
            'status' => $request->status->value,
            'statusLabel' => $request->status->label(),
            'previousOn' => $request->previous_on?->toDateString(),
            'proposedOn' => $request->proposed_on->toDateString(),
            'reason' => $request->reason,
            'requestedBy' => $request->requester?->name,
            'requestedAt' => $request->created_at?->format('j M Y'),
            'decisionNote' => $request->decision_note,
        ];
    }

    /**
     * Name the other side of the agreement from the viewer's point of view.
     */
    protected function counterpart(Agreement $agreement, bool $isStudentSide): string
    {
        return $isStudentSide
            ? ($agreement->project->team->clientProfile?->business_name ?? $agreement->project->team->name)
            : $agreement->currentRepresentative()->name;
    }
}

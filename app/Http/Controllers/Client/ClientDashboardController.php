<?php

namespace App\Http\Controllers\Client;

use App\Actions\Agreements\SummariseProgress;
use App\Actions\Messaging\UpcomingMeetings;
use App\Enums\AgreementStatus;
use App\Enums\ApplicationStatus;
use App\Enums\MilestoneStatus;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Agreement;
use App\Models\AgreementMilestone;
use App\Models\AgreementTask;
use App\Models\AnnouncementImage;
use App\Models\Application;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ClientDashboardController extends Controller
{
    /**
     * Show the client workspace overview.
     *
     * Three panels: calendar, progress, team. The counts, recent-activity feed
     * and shortlist that used to live here were taken off deliberately;
     * applications are read on the Recruit and posting screens, which is where
     * a client acts on them.
     */
    public function __invoke(Request $request, UpcomingMeetings $upcomingMeetings): Response
    {
        $team = $request->user()->currentTeam;

        return Inertia::render('client/dashboard', [
            'userName' => $request->user()->name,
            /* Clients post as many projects as they need; only the team permission decides. */
            'canPostProject' => Gate::allows('create', Project::class),
            /*
             * Clients no longer pass through the generic dashboard, so the
             * invitation prompt has to travel with them.
             */
            'pendingInvitations' => TeamInvitation::pendingForDashboard($request->user()->email),

            'announcement' => $this->announcement(),

            /*
             * Deferred so the frame paints first: each of these walks the
             * agreement and its milestones.
             */
            'currentProjects' => Inertia::defer(fn () => $this->currentProjects($team)),
            'projectTeam' => Inertia::defer(fn () => $this->projectTeam($team)),
            'calendarEvents' => Inertia::defer(fn () => $this->calendarEvents($team)),
            /*
             * Meetings booked in any thread this team can still open. Not
             * deferred: it is one small query, and a meeting starting in ten
             * minutes is the last thing that should arrive after a skeleton.
             */
            'upcomingMeetings' => $upcomingMeetings->handle($request->user()),
        ]);
    }

    /**
     * Every project the team is running, each with its task progress.
     *
     * A client runs as many projects at once as it likes, so the Project
     * progress panel takes a list and switches between them. Progress comes
     * from each signed agreement rather than the posting, and is the same
     * Granular Task Completion figure Project Management shows — both read
     * SummariseProgress. Empty when there is no live agreement, and the panel
     * says so rather than drawing an empty ring.
     *
     * @return list<array<string, mixed>>
     */
    protected function currentProjects(Team $team): array
    {
        return Agreement::query()
            ->where('team_id', $team->id)
            ->where('status', AgreementStatus::Active)
            ->with(['project', 'milestones.tasks'])
            ->latest('id')
            ->get()
            ->map(fn (Agreement $agreement): array => $this->presentProject($agreement))
            ->values()
            ->all();
    }

    /**
     * One running project for the Project progress panel.
     *
     * @return array<string, mixed>
     */
    protected function presentProject(Agreement $agreement): array
    {
        $summary = app(SummariseProgress::class)->handle($agreement);

        /*
         * Work moves on the checklist far more often than the contract row,
         * so "last updated" is whichever changed most recently.
         */
        $lastTaskChange = $agreement->milestones
            ->flatMap(fn (AgreementMilestone $milestone) => $milestone->tasks)
            ->max('updated_at');

        $updatedAt = collect([$agreement->updated_at, $lastTaskChange])->filter()->max();

        return [
            'agreementId' => $agreement->id,
            'title' => $agreement->project->title,
            'slug' => $agreement->project->slug,
            'reference' => $agreement->reference,
            'progress' => $summary['progress'],
            /* What the ring is counting, so it can say so. */
            'verifiedCount' => $summary['verifiedCount'],
            'submittedCount' => $summary['submittedCount'],
            'taskCount' => $summary['taskCount'],
            'dueOn' => $summary['dueOn'],
            'currentPhase' => $summary['currentPhase']['title'] ?? null,
            'nextMilestone' => $summary['nextMilestone'],
            'milestones' => $summary['phases'],
            'updatedAt' => $updatedAt?->diffForHumans(),
        ];
    }

    /**
     * The students accepted onto the team's postings while the work is ongoing.
     *
     * A finished collaboration (completed, closed or archived posting) drops
     * off the panel: the same Open / In progress reading the student
     * dashboard uses for "the project I am building".
     *
     * @return array<int, array<string, mixed>>
     */
    protected function projectTeam(Team $team): array
    {
        return $this->applications($team)
            ->withStatus(ApplicationStatus::Accepted)
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->whereIn('status', ProjectStatus::active()))
            ->with(['student.studentProfile', 'project', 'agreement.studentTeam'])
            ->get()
            ->flatMap(function (Application $application): array {
                $student = $application->student;

                /*
                 * The student the business took on, and the teammates they
                 * invited. The whole group builds this project — they are
                 * locked to it (User::isLockedToProject) and they write the
                 * checklist together — so a client looking at "Project team"
                 * has to see all of them, not only the name on the contract.
                 */
                $rows = [$this->teamMember(
                    $student,
                    $student->studentProfile?->headline ?? $application->project->title,
                    $application->project->slug,
                )];

                /* The team its agreement names: none for a Tier II student, who works alone (spec 2026-12-06). */
                foreach ($application->buildTeammates() as $teammate) {
                    /** @var Membership $membership */
                    $membership = $teammate->getRelation('pivot');

                    $rows[] = $this->teamMember(
                        $teammate,
                        $membership->jobTitle(),
                        $application->project->slug,
                    );
                }

                return $rows;
            })
            /*
             * One row per person, listing every one of the team's projects
             * they are on, so the panel can show the team of whichever
             * project is selected when the business runs several.
             */
            ->groupBy('id')
            ->map(fn ($rows): array => [
                ...$rows->first(),
                'projects' => $rows->pluck('projects')->flatten()->unique()->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Shape one person for the Project team panel.
     *
     * @return array<string, mixed>
     */
    protected function teamMember(User $student, string $role, string $projectSlug): array
    {
        return [
            'id' => $student->id,
            'name' => $student->name,
            'avatarUrl' => $student->avatarUrl(),
            'role' => $role,
            /* Presence, not membership: see User::isOnline(). */
            'isOnline' => $student->isOnline(),
            /* The slugs of the business's projects this person works on. */
            'projects' => [$projectSlug],
        ];
    }

    /**
     * Dated phases and task deadlines, so the calendar marks something real.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function calendarEvents(Team $team): array
    {
        /*
         * The student's working schedule where they have moved a phase on the
         * timeline, the agreed date where they have not — the calendar shows
         * when the work is actually expected, the same dates Project
         * Management draws.
         */
        $phases = AgreementMilestone::query()
            ->whereHas(
                'agreement',
                fn (Builder $query) => $query
                    ->where('team_id', $team->id)
                    ->where('status', AgreementStatus::Active),
            )
            ->where(fn (Builder $query) => $query->whereNotNull('ends_on')->orWhereNotNull('planned_ends_on'))
            ->with('agreement.project:id,slug,title')
            ->get()
            ->map(fn (AgreementMilestone $milestone): array => [
                'id' => $milestone->id,
                'kind' => 'phase',
                'title' => $milestone->title,
                'date' => $milestone->scheduledEndsOn()?->toDateString(),
                'label' => $milestone->scheduledEndsOn()?->format('j M Y'),
                'projectSlug' => $milestone->agreement->project->slug,
                /* Which project it belongs to, when the business runs several. */
                'projectTitle' => $milestone->agreement->project->title,
                'isDone' => $milestone->status === MilestoneStatus::Approved,
            ]);

        /*
         * Every task deadline too, and every date the student is asking to
         * move one to, so an approval shows up here the moment it is given
         * rather than only inside Project Management.
         */
        $tasks = AgreementTask::query()
            ->whereNotNull('due_on')
            ->whereHas('milestone.agreement', fn (Builder $query) => $query
                ->where('team_id', $team->id)
                ->where('status', AgreementStatus::Active))
            ->with(['milestone.agreement.project:id,slug,title', 'pendingDeadlineRequest'])
            ->get();

        $taskEvents = $tasks->map(fn (AgreementTask $task): array => [
            'id' => $task->id,
            'kind' => 'task',
            'title' => $task->title,
            'date' => $task->due_on?->toDateString(),
            'label' => $task->due_on?->format('j M Y'),
            'projectSlug' => $task->milestone->agreement->project->slug,
            'projectTitle' => $task->milestone->agreement->project->title,
            'isDone' => $task->status === TaskStatus::Verified,
        ]);

        $requestEvents = $tasks
            ->filter(fn (AgreementTask $task): bool => $task->pendingDeadlineRequest !== null)
            ->map(fn (AgreementTask $task): array => [
                'id' => $task->pendingDeadlineRequest->id,
                'kind' => 'request',
                'title' => __(':task (new date asked for)', ['task' => $task->title]),
                'date' => $task->pendingDeadlineRequest->proposed_on->toDateString(),
                'label' => $task->pendingDeadlineRequest->proposed_on->format('j M Y'),
                'projectSlug' => $task->milestone->agreement->project->slug,
                'projectTitle' => $task->milestone->agreement->project->title,
                'isDone' => false,
            ]);

        return $phases
            ->concat($taskEvents)
            ->concat($requestEvents)
            ->sortBy(fn (array $event): string => (string) $event['date'])
            ->values()
            ->all();
    }

    /**
     * Get the announcements block an administrator maintains.
     *
     * The same pictures the student dashboard shows, posted on the admin
     * Content screen — one Announcement reaching both modules. Images since
     * 2026-10-18 (owner).
     *
     * @return array{images: list<array{id: int, url: string}>, updatedAt: string|null}|null
     */
    protected function announcement(): ?array
    {
        return AnnouncementImage::forDashboard();
    }

    /**
     * Start an application query scoped to the team's postings.
     *
     * @return Builder<Application>
     */
    protected function applications(Team $team)
    {
        return Application::query()
            ->whereHas('project', fn ($query) => $query->withoutTrashed()->where('team_id', $team->id));
    }
}

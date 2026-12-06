<?php

namespace App\Actions\Student;

use App\Actions\Agreements\SummariseProgress;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Models\Agreement;
use App\Models\AnnouncementImage;
use App\Models\Application;
use App\Models\Project;
use App\Models\User;
use App\Support\StudentTier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Gathers everything the student dashboard shows.
 *
 * A posting carries no dates and no money — it is a brief. The schedule lives
 * on the signed agreement instead, so the ring reports the tasks the client
 * verified and the calendar marks the phase dates the student is working to.
 * Both fall back to nothing rather than to a guess: a student with no signed
 * agreement sees a dash, which is different from a zero.
 */
class BuildStudentDashboard
{
    /**
     * Build the dashboard payload for a student.
     *
     * @return array<string, mixed>
     */
    public function handle(User $student): array
    {
        /*
         * Every project the student is on: their own, and their team's — a
         * teammate works on the builds a teammate holds. A Tier II student can
         * be on up to three at once (StudentTier), so this is a list and the
         * panels switch between them.
         */
        $projects = $this->activeProjects($student);
        $agreements = $projects->mapWithKeys(fn (Project $project): array => [
            $project->id => $this->activeAgreement($project),
        ]);

        return [
            'projects' => $projects
                ->map(fn (Project $project): array => $this->project($project, $agreements[$project->id]))
                ->values()
                ->all(),
            'calendar' => ['marks' => $this->milestoneMarks($agreements->filter(), labelProjects: $projects->count() > 1)],
            /* Tier I or II and the active-project slots in use. */
            'tier' => StudentTier::summary($student),
            'announcement' => $this->announcement(),
        ];
    }

    /**
     * Get the agreement governing one build.
     *
     * Only an active one counts. A draft is a proposal, and reporting progress
     * against terms nobody has signed would put a number on work that has not
     * been agreed to yet.
     */
    protected function activeAgreement(Project $project): ?Agreement
    {
        return Agreement::query()
            ->where('project_id', $project->id)
            ->active()
            ->with('milestones.tasks.pendingDeadlineRequest')
            ->latest('version')
            ->first();
    }

    /**
     * Get the projects the student and their team are building, newest first.
     *
     * Accepted applications are the membership record: a project is the
     * student's when they were accepted onto it, or when its agreement names
     * their team as the team building it (StudentTier::buildApplications).
     *
     * @return Collection<int, Project>
     */
    protected function activeProjects(User $student): Collection
    {
        return Project::query()
            ->whereIn('id', StudentTier::buildApplications($student)->select('project_id'))
            ->whereIn('status', ProjectStatus::active())
            ->with(['team.clientProfile', 'members.studentProfile'])
            ->latest('published_at')
            ->latest('id')
            ->get();
    }

    /**
     * Shape the active project and the team on it.
     *
     * @return array<string, mixed>|null
     */
    protected function project(Project $project, ?Agreement $agreement): array
    {
        /*
         * The same Granular Task Completion figures Project Management and the
         * client dashboard draw: tasks the client verified over every task.
         */
        $summary = $agreement === null ? null : app(SummariseProgress::class)->handle($agreement);

        return [
            'title' => $project->title,
            'slug' => $project->slug,
            'client' => $project->team->clientProfile?->business_name ?? $project->team->name,
            'statusLabel' => $project->status->label(),
            /*
             * Null without an agreement — the ring shows a dash rather than a
             * percentage nothing supports. With one, it is the share of tasks
             * the client verified, and the card says "x of y tasks verified"
             * so it cannot be read as the student's own estimate.
             */
            'progress' => $summary['progress'] ?? null,
            'verifiedCount' => $summary['verifiedCount'] ?? null,
            'submittedCount' => $summary['submittedCount'] ?? null,
            'taskCount' => $summary['taskCount'] ?? null,
            'currentPhase' => $summary['currentPhase']['title'] ?? null,
            'nextMilestone' => $summary['nextMilestone'] ?? null,
            'phases' => $summary['phases'] ?? [],
            'dueDate' => $agreement?->ends_on?->format('j M Y'),
            'agreementId' => $agreement?->id,
            /*
             * Everyone building it: the students the client accepted, and the
             * teammates each of them invited. A teammate reading their own
             * dashboard has to find themselves here — they are on this build
             * as much as the person who signed for it.
             */
            'team' => $project->members
                ->flatMap(fn (User $member): array => [
                    [
                        'name' => $member->name,
                        'role' => $member->studentProfile?->headline,
                        'isAvailable' => (bool) ($member->studentProfile?->is_available ?? false),
                    ],
                    ...$this->buildTeammates($project, $member)->map(fn (User $teammate): array => [
                        'name' => $teammate->name,
                        'role' => $teammate->studentProfile?->headline
                            ?? $teammate->getRelation('pivot')->jobTitle(),
                        'isAvailable' => (bool) ($teammate->studentProfile?->is_available ?? false),
                    ])->all(),
                ])
                ->unique('name')
                ->values()
                ->all(),
        ];
    }

    /**
     * The teammates building one project beside the student accepted onto it:
     * the team its agreement names, none for a Tier II student (spec 2026-12-06).
     *
     * @return Collection<int, User>
     */
    protected function buildTeammates(Project $project, User $member): Collection
    {
        return Application::query()
            ->where('project_id', $project->id)
            ->where('user_id', $member->id)
            ->where('status', ApplicationStatus::Accepted)
            ->first()
            ?->buildTeammates() ?? new Collection;
    }

    /**
     * Index the agreed milestone dates by the day they fall on.
     *
     * Every month's, not only this one's: the calendar card builds its month
     * grid in the browser and can be paged, so it needs the whole schedule to
     * mark whichever month is shown. Building the grid there also puts
     * "today" on the viewer's own date — the app runs in UTC, so a grid built
     * here showed yesterday as today until 8 AM in the Philippines. Without a
     * signed agreement there are no marks, because a posting carries no dates.
     *
     * A milestone that starts and ends on the same day is one mark, not two —
     * the calendar has one cell to say it with.
     *
     * Across every active project, and labelled with the project's title when
     * there is more than one, so a Tier II student can tell whose date it is.
     *
     * @param  SupportCollection<int, Agreement>  $agreements
     * @return array<string, string>
     */
    protected function milestoneMarks(SupportCollection $agreements, bool $labelProjects = false): array
    {
        $marks = [];

        foreach ($agreements as $agreement) {
            $prefix = $labelProjects ? $agreement->project->title.': ' : '';

            /* The working schedule: planned dates where the student moved a phase, agreed ones otherwise. */
            foreach ($agreement->milestones as $milestone) {
                $starts = $milestone->scheduledStartsOn()?->toDateString();
                $ends = $milestone->scheduledEndsOn()?->toDateString();

                /* A milestone that starts and ends on the same day is one mark, not two. */
                if ($starts !== null && $starts === $ends) {
                    $this->addMark($marks, $starts, $prefix.$milestone->title);

                    continue;
                }

                if ($starts !== null) {
                    $this->addMark($marks, $starts, $prefix.$milestone->title.' starts');
                }

                if ($ends !== null) {
                    $this->addMark($marks, $ends, $prefix.$milestone->title.' due');
                }
            }

            /*
             * Task deadlines, and any date the team is asking to move one to —
             * the same dates Project Management draws, so an approval shows
             * here too.
             */
            foreach ($agreement->milestones as $milestone) {
                foreach ($milestone->tasks as $task) {
                    if ($task->due_on !== null && $task->status !== TaskStatus::Verified) {
                        $this->addMark($marks, $task->due_on->toDateString(), $prefix.$task->title.' due');
                    }

                    if ($task->pendingDeadlineRequest !== null) {
                        $this->addMark($marks, $task->pendingDeadlineRequest->proposed_on->toDateString(), $prefix.$task->title.' (new date asked for)');
                    }
                }
            }
        }

        return $marks;
    }

    /**
     * Put a line on a calendar day, beside whatever is already there.
     *
     * @param  array<string, string>  $marks
     */
    protected function addMark(array &$marks, string $date, string $label): void
    {
        $marks[$date] = isset($marks[$date]) ? $marks[$date].' · '.$label : $label;
    }

    /**
     * Get the announcements block an administrator maintains.
     *
     * Images since 2026-10-18 (owner), the same ones the client dashboard shows.
     *
     * @return array{images: list<array{id: int, url: string}>, updatedAt: string|null}|null
     */
    protected function announcement(): ?array
    {
        return AnnouncementImage::forDashboard();
    }
}

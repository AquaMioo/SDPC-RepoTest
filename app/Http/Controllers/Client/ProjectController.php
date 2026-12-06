<?php

namespace App\Http\Controllers\Client;

use App\Actions\Client\DuplicateProject;
use App\Actions\Client\SaveProject;
use App\Enums\ProjectCategory;
use App\Enums\ProjectStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\SaveProjectRequest;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Client\ProjectStatusChanged;
use App\Rules\UniquePostingTitle;
use App\Services\Recommendation\RecommendationService;
use App\Support\StudentGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    /**
     * List the acting team's postings.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Project::class);

        $projects = Project::query()
            ->forTeam($request->user()->currentTeam)
            ->with('skills')
            ->withCount([
                'applications',
                'applications as pending_applications_count' => fn ($query) => $query->awaitingDecision(),
            ])
            ->latest()
            ->paginate(12)
            ->withQueryString()
            ->through(fn (Project $project) => $this->toListItem($project));

        return Inertia::render('client/projects/index', [
            'projects' => $projects,
            'statuses' => $this->statusOptions(),
            /*
             * One posting at a time, so the board hides the post button rather
             * than walking the client into a 403 they cannot act on.
             */
            'canCreate' => Gate::allows('create', Project::class),
        ]);
    }

    /**
     * Show the posting form.
     */
    public function create(): Response
    {
        Gate::authorize('create', Project::class);

        return Inertia::render('client/projects/create', [
            /*
             * The form tells the client what happens when they hit publish, so
             * it has to know whether review is switched on. Hardcoded copy
             * promised admin screening even when the posting went live
             * immediately.
             */
            'reviewedBeforeGoingLive' => ! config('projects.auto_approve'),
            'categories' => ProjectCategory::values(),
        ]);
    }

    /**
     * Store a new posting.
     */
    public function store(SaveProjectRequest $request, SaveProject $saveProject): RedirectResponse
    {
        $project = $saveProject->create(
            $request->user()->currentTeam,
            $request->user(),
            $request->validated(),
        );

        return to_route('projects.show', $project)
            ->with('success', $project->status === ProjectStatus::Draft
                ? 'Draft saved.'
                : 'Project submitted for review.');
    }

    /**
     * Show a single posting.
     */
    public function show(Team $currentTeam, Project $project, RecommendationService $recommendations): Response
    {
        Gate::authorize('view', $project);

        $project->load(['skills', 'attachments', 'creator']);

        return Inertia::render('client/projects/show', [
            'project' => $this->toDetail($project),
            'applicantCounts' => [
                'total' => $project->applications()->count(),
                'pending' => $project->applications()->awaitingDecision()->count(),
                'accepted' => $project->members()->count(),
            ],
            /*
             * AI-recommended students for THIS posting, deferred.
             *
             * Deferred because it is the one thing on this screen that can
             * take a second: scoring calls a model. The brief renders straight
             * away and the candidates arrive after, rather than the whole page
             * waiting on Google.
             *
             * Only for a posting that is actually live. A draft has not been
             * approved and nobody can apply to it, so recommending people for
             * it would invite a client to reach out on the strength of a
             * posting no student can even see.
             */
            'recommended' => Inertia::defer(
                fn (): array => $project->status === ProjectStatus::Open
                    ? $this->recommendedStudents($project, $recommendations)
                    : [],
            ),
        ]);
    }

    /**
     * The best-matching students for one posting, shaped for the screen.
     *
     * Anyone who already has an application here is left out: they are on the
     * applicants screen, and recommending somebody who has already written to
     * you reads as the system having lost track of them.
     *
     * @return list<array<string, mixed>>
     */
    protected function recommendedStudents(Project $project, RecommendationService $recommendations): array
    {
        $scores = $recommendations->scoresFor($project);

        if ($scores->isEmpty()) {
            return [];
        }

        $applied = $project->applications()->pluck('user_id')->all();

        /* A Tier I team is recommended once, under its Group Name (spec 2026-12-06). */
        $groups = StudentGroup::forStudents($scores->keys());

        return User::query()
            ->whereIn('id', $scores->keys()->all())
            ->whereNotIn('id', $applied)
            ->with('studentProfile.course')
            ->get()
            /* Every student is recommended, whatever either side has finished before (StudentTier). */
            ->map(fn (User $student): array => [
                'id' => $student->id,
                'name' => $groups->get($student->id)?->name() ?? $student->name,
                'isTeam' => $groups->has($student->id),
                'memberCount' => $groups->get($student->id)?->members->count(),
                'headline' => $student->studentProfile?->headline,
                'course' => $student->studentProfile?->course?->abbreviation
                    ?? $student->studentProfile?->course?->name,
                'yearLevel' => $student->studentProfile?->year_level,
                'compatibility' => $scores[$student->id]['compatibility'] ?? 0,
                'insight' => $scores[$student->id]['reason']['insight'] ?? null,
            ])
            ->sortByDesc('compatibility')
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * Show the edit form for a posting.
     */
    public function edit(Team $currentTeam, Project $project): Response
    {
        Gate::authorize('update', $project);

        $project->load(['skills']);

        return Inertia::render('client/projects/edit', [
            'project' => $this->toDetail($project),
            /* The list, plus this posting's own category if it predates the list. */
            'categories' => ProjectCategory::acceptedFor($project->category),
        ]);
    }

    /**
     * Update a posting.
     */
    public function update(SaveProjectRequest $request, Team $currentTeam, Project $project, SaveProject $saveProject): RedirectResponse
    {
        $saveProject->update($project, $request->validated());

        return to_route('projects.show', $project)->with('success', 'Project updated.');
    }

    /**
     * Archive a posting without deleting it.
     */
    public function archive(Team $currentTeam, Project $project): RedirectResponse
    {
        Gate::authorize('archive', $project);

        $previousStatus = $project->status;

        $project->update([
            'status' => ProjectStatus::Archived,
            'applications_open' => false,
        ]);

        Notification::send(
            $project->team->members,
            new ProjectStatusChanged($project->refresh(), $previousStatus),
        );

        return back()->with('success', 'Project archived.');
    }

    /**
     * Bring an archived posting back (spec 2026-12-04).
     *
     * It returns through the ordinary publishing workflow rather than to a
     * remembered status: a posting that was published goes back through
     * SaveProject::resolveStatus — straight to Open while postings are
     * auto-approved, so it is on the student board again with applications
     * open — and one archived as a draft, never published, is a draft again.
     * Archiving set aside the duplicate-title check (UniquePostingTitle counts
     * only unfinished postings), so it is asked again here.
     */
    public function unarchive(Team $currentTeam, Project $project, SaveProject $saveProject): RedirectResponse
    {
        Gate::authorize('unarchive', $project);

        $duplicate = Validator::make(
            ['title' => $project->title],
            ['title' => [new UniquePostingTitle($project->team, $project->id)]],
        );

        if ($duplicate->fails()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $duplicate->errors()->first('title')]);

            return back();
        }

        $project->update([
            'status' => $project->published_at === null
                ? ProjectStatus::Draft
                : $saveProject->resolveStatus(ProjectStatus::PendingReview),
            'applications_open' => true,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $project->status === ProjectStatus::Open
            ? __('Project unarchived. Students can see it again under Get Client.')
            : __('Project unarchived. It is :status again.', ['status' => mb_strtolower($project->status->label())])]);

        return back();
    }

    /**
     * Copy a posting into a new draft.
     */
    public function duplicate(Request $request, Team $currentTeam, Project $project, DuplicateProject $duplicateProject): RedirectResponse
    {
        Gate::authorize('duplicate', $project);

        $copy = $duplicateProject->handle($project, $request->user());

        return to_route('projects.edit', $copy)->with('success', 'Draft created from an existing posting.');
    }

    /**
     * Pause or resume applications on a posting.
     */
    public function toggleApplications(Team $currentTeam, Project $project): RedirectResponse
    {
        Gate::authorize('toggleApplications', $project);

        $project->update(['applications_open' => ! $project->applications_open]);

        return back()->with('success', $project->applications_open
            ? 'Applications reopened.'
            : 'Applications closed.');
    }

    /**
     * Delete a posting.
     */
    public function destroy(Team $currentTeam, Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);

        $project->delete();

        return to_route('projects.index')->with('success', 'Project deleted.');
    }

    /**
     * Shape a project for the board listing.
     *
     * @return array<string, mixed>
     */
    protected function toListItem(Project $project): array
    {
        return [
            'slug' => $project->slug,
            'title' => $project->title,
            'category' => $project->category,
            'status' => $project->status->value,
            'statusLabel' => $project->statusLabel(),
            'applicationsOpen' => $project->isAcceptingApplications(),
            'applicationsCount' => $project->applications_count,
            'pendingApplicationsCount' => $project->pending_applications_count,
            'skills' => $project->skills->pluck('name'),
        ];
    }

    /**
     * Shape a project for the detail and edit screens.
     *
     * @return array<string, mixed>
     */
    protected function toDetail(Project $project): array
    {
        return [
            'slug' => $project->slug,
            'title' => $project->title,
            'description' => $project->description,
            'objectives' => $project->objectives,
            'category' => $project->category,
            'industry' => $project->industry,
            'status' => $project->status->value,
            'statusLabel' => $project->statusLabel(),
            'isEditable' => $project->status->isEditable(),
            /* A running or delivered build ends through Complete project only. */
            'isArchivable' => $project->status->isArchivable(),
            /* Off the student board; editable, and offered Unarchive. */
            'isArchived' => $project->status === ProjectStatus::Archived,
            /* A draft is client-only, and saying so is half the fix. */
            'isDraft' => $project->status === ProjectStatus::Draft,
            'applicationsOpen' => $project->applications_open,
            'isAcceptingApplications' => $project->isAcceptingApplications(),
            'skills' => $project->skills->pluck('name'),
            'attachments' => $project->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'name' => $attachment->original_name,
                'size' => $attachment->humanSize(),
            ]),
            'publishedAt' => $project->published_at?->toDateTimeString(),
        ];
    }

    /**
     * Get the status filter options for the board.
     *
     * @return array<array{value: string, label: string}>
     */
    protected function statusOptions(): array
    {
        return collect(ProjectStatus::cases())
            ->map(fn (ProjectStatus $status) => [
                'value' => $status->value,
                'label' => $status->label(),
            ])
            ->all();
    }
}

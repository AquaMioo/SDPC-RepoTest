<?php

namespace App\Http\Controllers\Client;

use App\Data\StudentFilters;
use App\Enums\SkillType;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Project;
use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\Team;
use App\Models\User;
use App\Services\Matching\ScopeProfile;
use App\Services\Matching\SkillInference;
use App\Services\Recommendation\RecommendationService;
use App\Services\Recommendation\ScoresFreeText;
use App\Support\StudentGroup;
use App\Support\StudentTier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class RecruitController extends Controller
{
    /**
     * Students to a page.
     *
     * Five, with a footer for the rest. Ranking happens across the whole set
     * before paging (see rankedByScope), so this only decides how many a
     * reader meets at once.
     */
    private const PER_PAGE = 5;

    /**
     * Every student's Tier I group, keyed by user id, placed once per request.
     *
     * @var Collection<int, StudentGroup>|null
     */
    private ?Collection $groups = null;

    /**
     * Discover student developers, optionally ranked against a posting.
     */
    public function __invoke(Request $request, RecommendationService $recommendations): Response
    {
        $filters = StudentFilters::fromRequest($request);
        $project = $this->contextProject($request);

        /*
         * The advanced search: a client describes the system they want built
         * rather than picking tags for a stack they have no reason to know.
         * The mirror of the student board's capstone dialog, and the reason
         * the skill filters could go — this is the question those chips were
         * a clumsy way of asking.
         *
         * It outranks the one-line search box when both are set: two written
         * sentences say far more about a brief than a word typed into a
         * filter, and the box still filters by name and school on its own.
         */
        $idea = [
            'title' => trim((string) $request->query('idea_title', '')),
            'description' => trim((string) $request->query('idea_description', '')),
        ];
        $ideaText = trim($idea['title'].'
'.$idea['description']);

        $scopeText = $ideaText !== '' ? $ideaText : $filters->search;
        $scope = $this->scope($project, $scopeText);

        /*
         * A search box that does two jobs. "Reyes" is a name to filter on, but
         * "POS to my website system" is a description of work — matching that
         * against names and headlines finds nobody, which made the whole
         * feature unreachable. When the words describe a scope, they rank
         * instead of filter.
         */
        $isScopeSearch = $project === null
            && $scope !== null
            && $recommendations instanceof ScoresFreeText;

        /*
         * The list is the slow half: ranking asks the model, which takes
         * seconds when nothing is cached. So the screen paints first — the
         * search box, the brief, the skills the scope implies — and the
         * ranked students arrive as one deferred group behind a skeleton.
         * The group's props share one computation (resolved once per request),
         * so the model is asked at most once.
         */
        $list = null;
        $resolveList = function () use (&$list, $request, $recommendations, $filters, $project, $scope, $scopeText, $isScopeSearch): array {
            return $list ??= $this->rankedList($request, $recommendations, $filters, $project, $scope, $scopeText, $isScopeSearch);
        };

        return Inertia::render('client/recruit', [
            'students' => Inertia::defer(fn () => $resolveList()['students'], 'ranking'),
            'filters' => $filters->toArray(),
            /*
             * Echoed back so the dialog reopens with what was written, and the
             * screen can say what it is ranking against.
             */
            'idea' => $idea,
            'context' => $project === null ? null : [
                'slug' => $project->slug,
                'title' => $project->title,
            ],
            /*
             * Match my project's dropdown: this business's own Open/Active
             * projects, read from the database. Picking one ranks students
             * against everything saved on it (ScopeProfile::fromProject).
             */
            'matchableProjects' => $this->matchableProjects($request)
                ->orderBy('title')
                ->get(['slug', 'title', 'status'])
                ->map(fn (Project $matchable): array => [
                    'slug' => $matchable->slug,
                    'title' => $matchable->title,
                    'statusLabel' => $matchable->status->label(),
                ])
                ->values()
                ->all(),
            /* True only when something was actually scored on this request. */
            'matchingEnabled' => Inertia::defer(fn () => $resolveList()['matchingEnabled'], 'ranking'),
            'scopeSkills' => $this->scopeSkills($project, $scopeText),
            'highlight' => Inertia::defer(fn () => $resolveList()['highlight'], 'ranking'),
        ]);
    }

    /**
     * Find, rank and page the students, and describe the best match.
     *
     * A scope search is scored once, across every candidate, before paging
     * (rankedByScope) and those same scores label the cards. It used to be
     * scored a second time for the page alone — a different candidate list,
     * so a different cache key and a second call to the model on every
     * search, and percentages that could disagree with the order.
     *
     * @return array{students: LengthAwarePaginator<int, array<string, mixed>>, matchingEnabled: bool, highlight: array<string, mixed>|null}
     */
    protected function rankedList(
        Request $request,
        RecommendationService $recommendations,
        StudentFilters $filters,
        ?Project $project,
        ?ScopeProfile $scope,
        ?string $scopeText,
        bool $isScopeSearch,
    ): array {
        [$students, $scores] = $isScopeSearch
            ? $this->rankedByScope($filters, $scope, $recommendations, $request)
            : [
                $this->query($filters, $request->user()->currentTeam)->paginate(self::PER_PAGE)->withQueryString(),
                $project !== null ? $recommendations->scoresFor($project) : collect(),
            ];

        $threads = $this->openThreads($request->user()->currentTeam, $students->getCollection());
        $invitations = $this->pendingInvitations($request->user()->currentTeam, $students->getCollection());

        $students->through(fn (StudentProfile $profile) => $this->toCard(
            $profile,
            $scores->get($profile->user_id),
            $threads->get($profile->user_id),
            $this->groups()->get($profile->user_id),
            $invitations->get($profile->user_id, []),
        ));

        return [
            'students' => $students,
            'matchingEnabled' => $scores->isNotEmpty(),
            'highlight' => $this->highlight($students->getCollection(), $scores),
        ];
    }

    /**
     * Describe the strongest match on the page, for the matching rail.
     *
     * The per-factor bars are the half of the answer a single percentage
     * cannot give. Returns null whenever nothing on this page was scored, so
     * the rail is absent rather than showing zeroed-out bars that read as a
     * failed match.
     *
     * @param  Collection<int, array<string, mixed>>  $cards
     * @param  Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>  $scores
     * @return array<string, mixed>|null
     */
    protected function highlight(Collection $cards, Collection $scores): ?array
    {
        $best = $cards
            ->filter(fn (array $card): bool => $card['compatibility'] !== null)
            ->sortByDesc('compatibility')
            ->first();

        if ($best === null) {
            return null;
        }

        $reason = $scores->get($best['id'])['reason'] ?? [];

        return [
            'name' => $best['name'],
            'compatibility' => $best['compatibility'],
            'factors' => $reason['factors'] ?? [],
            'recommendation' => $reason['recommendation'] ?? null,
            'matchedSkills' => $reason['matchedSkills'] ?? [],
        ];
    }

    /**
     * Build the filtered student query.
     *
     * @return Builder<StudentProfile>
     */
    protected function query(StudentFilters $filters, Team $client, bool $applySearch = true): Builder
    {
        /*
         * Every student, whatever either side has finished and however busy
         * they are: a student at their tier's limit stays listed, and their
         * card says so (toCard's capacity) rather than vanishing (StudentTier).
         */
        $groups = $this->groups();

        return StudentProfile::query()
            /*
             * A Tier I team is listed once, under its Group Name, through its
             * representative (spec 2026-12-06): its other members never appear
             * as cards of their own beside it.
             */
            ->whereNotIn('user_id', $groups
                ->filter(fn (StudentGroup $group, int $userId): bool => $group->representative->id !== $userId)
                ->keys()
                ->all())
            /*
             * The credential and the third-party check are both read by
             * User::isVerifiedStudent(), which the row draws a badge off —
             * without them that is two queries per student on the page.
             */
            ->with([
                'user.latestStudentCredential',
                'user.studentVerifications',
                'school',
                'course',
                'skills',
                'portfolioItems',
            ])
            ->when($filters->availableOnly, fn (Builder $query) => $query->available())
            ->when($applySearch ? $filters->search : null, fn (Builder $query, string $search) => $query
                ->where(fn (Builder $inner) => $inner
                    ->whereHas('user', fn (Builder $user) => $user->where('name', 'like', "%{$search}%"))
                    ->orWhere('headline', 'like', "%{$search}%")
                    ->orWhereHas('skills', fn (Builder $skill) => $skill->where('name', 'like', "%{$search}%"))
                    /* A Tier I team by its Group Name, any Group Skill, or a member's school. */
                    ->orWhereIn('user_id', $groups
                        ->filter(fn (StudentGroup $group): bool => $group->matchesSearch($search))
                        ->map(fn (StudentGroup $group): int => $group->representative->id)
                        ->unique()
                        ->values()
                        ->all())))
            ->when($filters->school, fn (Builder $query, string $slug) => $query
                ->whereHas('school', fn (Builder $school) => $school->where('slug', $slug)))
            ->when($filters->course, fn (Builder $query, string $slug) => $query
                ->whereHas('course', fn (Builder $course) => $course->where('slug', $slug)))
            ->when($filters->yearLevel, fn (Builder $query, int $level) => $query->where('year_level', $level))
            ->when($filters->minimumRating, fn (Builder $query, float $rating) => $query->where('rating_average', '>=', $rating))
            ->when($filters->minimumCompletedProjects, fn (Builder $query, int $count) => $query
                ->where('completed_projects_count', '>=', $count))
            /**
             * Every selected skill must be present, not just any of them —
             * a partial match is not what the filter chips imply.
             */
            ->when($filters->skills, function (Builder $query, array $slugs) {
                foreach ($slugs as $slug) {
                    $query->whereHas('skills', fn (Builder $skill) => $skill->where('slug', $slug));
                }
            })
            ->when($filters->sort === StudentFilters::SORT_RATING,
                fn (Builder $query) => $query->orderByDesc('rating_average'))
            ->when($filters->sort === StudentFilters::SORT_EXPERIENCE,
                fn (Builder $query) => $query->orderByDesc('completed_projects_count'))
            ->when($filters->sort === StudentFilters::SORT_NAME,
                fn (Builder $query) => $query->orderBy(
                    User::select('name')->whereColumn('users.id', 'student_profiles.user_id'),
                ))
            /**
             * Recommended has no scores to sort by yet, so it falls back to a
             * stable, sensible default rather than an arbitrary id order.
             */
            ->when($filters->sort === StudentFilters::SORT_RECOMMENDED, fn (Builder $query) => $query
                ->orderByDesc('rating_average')
                ->orderByDesc('completed_projects_count'))
            ->orderBy('id');
    }

    /**
     * Resolve the posting the recruiter is filtering against, if any.
     *
     * Only one of the business's own Open/Active projects (Project::active:
     * open or in progress) — the same list the Match my project dropdown
     * offers (matchableProjects). A slug of another business's project, or
     * of an archived, completed, draft or closed one, matches nothing, so the
     * page falls back to the unranked list rather than matching against it.
     */
    protected function contextProject(Request $request): ?Project
    {
        if (! $request->filled('project')) {
            return null;
        }

        return $this->matchableProjects($request)
            ->where('slug', $request->query('project'))
            ->first();
    }

    /**
     * The business's projects a client may match students against.
     *
     * @return Builder<Project>
     */
    protected function matchableProjects(Request $request): Builder
    {
        return Project::query()
            ->forTeam($request->user()->currentTeam)
            ->active();
    }

    /**
     * Resolve the scope being matched against, if there is one.
     */
    protected function scope(?Project $project, ?string $search): ?ScopeProfile
    {
        $inference = app(SkillInference::class);

        $scope = match (true) {
            $project !== null => ScopeProfile::fromProject($project, $inference),
            $search !== null => ScopeProfile::fromSearch($search, $inference),
            default => null,
        };

        return $scope?->isMeaningful() === true ? $scope : null;
    }

    /**
     * Rank students against a described scope, best fit first.
     *
     * Scoring happens before paging rather than after, or "best match" would
     * only mean "best on whichever page you happen to be looking at".
     *
     * Returns the scores with the page, so the cards read the same judgement
     * the order came from.
     *
     * @return array{0: LengthAwarePaginator<int, StudentProfile>, 1: Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>}
     */
    protected function rankedByScope(
        StudentFilters $filters,
        ScopeProfile $scope,
        /*
         * The contract, not a driver. This read ComputedRecommendationService
         * and __invoke() had already been changed to test for ScoresFreeText,
         * so the moment a second capable driver was bound the scope search
         * died with a TypeError instead of ranking. See
         * .ai/rules/recommendation.md — the same trap, one call site later.
         */
        ScoresFreeText $recommendations,
        Request $request,
    ): array {
        $wanted = $scope->allSkills();

        $candidates = $this->query($filters, $request->user()->currentTeam, applySearch: false)
            /*
             * Anyone holding at least one skill the scope calls for — a Tier I
             * team when any member does, since its Group Skills are everyone's.
             * Without this every student on the platform is a candidate, and
             * the ones scoring near zero drown the ones who can do the work.
             */
            ->where(fn (Builder $query) => $query
                ->whereHas('skills', fn (Builder $skill) => $skill->whereIn('slug', $wanted))
                ->orWhereIn('user_id', $this->groups()
                    ->filter(fn (StudentGroup $group): bool => $group->skills()->pluck('slug')->intersect($wanted)->isNotEmpty())
                    ->map(fn (StudentGroup $group): int => $group->representative->id)
                    ->unique()
                    ->values()
                    ->all()))
            ->get();

        /* A Tier I team is judged on its Group Skills and Group Description. */
        $candidates = StudentGroup::asCandidates($candidates, $this->groups());

        $scores = $recommendations->scoresForSearch($scope->text, $candidates);

        $ranked = $candidates
            ->sortByDesc(fn (StudentProfile $profile) => $scores->get($profile->user_id)['compatibility'] ?? 0)
            ->values();

        $perPage = self::PER_PAGE;
        $page = max(1, (int) $request->query('page', 1));

        return [
            new LengthAwarePaginator(
                $ranked->forPage($page, $perPage)->values(),
                $ranked->count(),
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()],
            ),
            $scores,
        ];
    }

    /**
     * Get the skills the current scope implies, for the client to see.
     *
     * This is the half of the answer a percentage cannot give: searching "POS
     * for my store" should say out loud that building one means payment
     * integration and MySQL, so the client knows what they are shopping for.
     *
     * @return list<array{name: string, slug: string, isRequired: bool}>
     */
    protected function scopeSkills(?Project $project, ?string $search): array
    {
        $inference = app(SkillInference::class);

        $scope = match (true) {
            $project !== null => ScopeProfile::fromProject($project, $inference),
            $search !== null => ScopeProfile::fromSearch($search, $inference),
            default => null,
        };

        if ($scope === null || ! $scope->isMeaningful()) {
            return [];
        }

        $required = $scope->requiredSkills->flip();

        return Skill::query()
            ->whereIn('slug', $scope->allSkills())
            ->orderBy('name')
            ->get(['slug', 'name'])
            ->map(fn (Skill $skill) => [
                'slug' => $skill->slug,
                'name' => $skill->name,
                'isRequired' => $required->has($skill->slug),
            ])
            ->values()
            ->all();
    }

    /**
     * Map each listed student to a posting they can already be messaged through.
     *
     * A conversation needs an applications row behind it, so the grid's Message
     * button is only live for students this team has already invited or hired.
     * Without this the button would 403 for almost everyone on the page.
     *
     * @param  EloquentCollection<int, StudentProfile>  $profiles
     * @return Collection<int, int>
     */
    protected function openThreads(Team $team, EloquentCollection $profiles): Collection
    {
        if ($profiles->isEmpty()) {
            return collect();
        }

        return Application::query()
            ->whereIn('user_id', $profiles->pluck('user_id'))
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->where('team_id', $team->id))
            /* Ascending, so the newest row is the one left standing per student. */
            ->orderBy('id')
            ->pluck('project_id', 'user_id');
    }

    /**
     * This business's invitations still waiting on each listed student.
     *
     * The card says so and offers Cancel invitation (spec 2026-12-06), so a
     * client is never stuck with an invitation they cannot take back.
     *
     * @param  EloquentCollection<int, StudentProfile>  $profiles
     * @return Collection<int, list<array{id: int, projectSlug: string, projectTitle: string}>>
     */
    protected function pendingInvitations(Team $team, EloquentCollection $profiles): Collection
    {
        if ($profiles->isEmpty()) {
            return collect();
        }

        return Application::query()
            ->pendingInvitations()
            ->whereIn('user_id', $profiles->pluck('user_id'))
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->where('team_id', $team->id))
            ->with('project:id,slug,title')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id')
            ->map(fn (Collection $rows): array => $rows
                ->map(fn (Application $invitation): array => [
                    'id' => $invitation->id,
                    'projectSlug' => $invitation->project->slug,
                    'projectTitle' => $invitation->project->title,
                ])
                ->values()
                ->all());
    }

    /**
     * Shape a student for the recruit grid.
     *
     * @param  array{score: float, compatibility: int, reason: array<string, mixed>}|null  $score
     * @param  list<array{id: int, projectSlug: string, projectTitle: string}>  $pendingInvitations
     * @return array<string, mixed>
     */
    protected function toCard(StudentProfile $profile, ?array $score, ?int $messageableProjectId = null, ?StudentGroup $group = null, array $pendingInvitations = []): array
    {
        /*
         * A Tier I student is a team, alone or with others (spec 2026-12-06):
         * the card shows the Group Name, Group Description and the combined
         * Group Skills, and every button still runs through the
         * representative's account (this card's id). A Tier II student is an
         * individual: their own name, Description and Skills.
         */
        $skills = $group?->skills()->pluck('name') ?? $profile->skills->pluck('name');

        return [
            'id' => $profile->user_id,
            'name' => $group?->name() ?? $profile->user->name,
            'isTeam' => $group !== null,
            /* The person behind a team card: who invitations and messages reach. */
            'representative' => $group === null ? null : $profile->user->name,
            'memberCount' => $group?->members->count(),
            'description' => $group?->description() ?? $profile->biography,
            /* Every member's school for a team, the student's own otherwise. */
            'schools' => $group?->schools() ?? array_values(array_filter([$profile->school?->name])),
            /*
             * Through avatarUrl(), so an uploaded picture wins over whatever
             * Google last handed over. The grid drew a generic silhouette for
             * everybody before this.
             */
            'avatarUrl' => $profile->user->avatarUrl(),
            'headline' => $profile->headline,
            'school' => $profile->school?->name,
            'course' => $profile->course?->abbreviation ?? $profile->course?->name,
            'yearLevel' => $profile->year_level,
            'rating' => (float) $profile->rating_average,
            'ratingCount' => $profile->ratings_count,
            'completedProjects' => $profile->completed_projects_count,
            /* Shown under the name to everybody (owner, 2026-10-09). */
            'isDeactivated' => $profile->user->isDeactivated(),
            /*
             * Presentation only, and deliberately so: what a student may
             * actually do still answers to isVerifiedForOperating().
             */
            'isVerified' => $profile->user->isVerifiedStudent(),
            'location' => $profile->displayLocation(),
            /*
             * Work they have actually documented. The design put two lines of
             * proof under each name; these are the only ones the database can
             * stand behind, so an empty portfolio simply shows none.
             */
            'highlights' => $profile->portfolioItems
                ->sortByDesc('is_featured')
                ->sortBy('position')
                ->take(2)
                ->pluck('title')
                ->values()
                ->all(),
            /*
             * No rate on the card. The work is a capstone build, and what the
             * arrangement is gets settled between the two of them in messages,
             * not advertised as an hourly price on a grid.
             */
            'isAvailable' => $profile->is_available,
            'skills' => $skills->take(4)->values(),
            /* All of them, so the card can say "+N more" past the four it shows. */
            'skillCount' => $skills->count(),
            /** Null means the card sends them to the profile to invite first. */
            'messageableProjectId' => $messageableProjectId,
            /* This business's invitations still waiting on them, each with Cancel invitation. */
            'pendingInvitations' => $pendingInvitations,
            'compatibility' => $score['compatibility'] ?? null,
            /*
             * The reasoning, not just the number. A percentage on its own
             * gives a client nothing to decide with.
             */
            'insight' => $score['reason']['insight'] ?? null,
            'matchedSkills' => $score['reason']['matchedSkills'] ?? [],
            'missingSkills' => $score['reason']['missingSkills'] ?? [],
            /*
             * Tier and active-project slots. A student at their limit stays on
             * the list; the card shows it so a client knows why an invitation
             * cannot be accepted until a slot opens (StudentTier).
             */
            'capacity' => StudentTier::summary($profile->user),
        ];
    }

    /**
     * Every student's Tier I group, keyed by user id (StudentGroup::forStudents).
     *
     * @return Collection<int, StudentGroup>
     */
    protected function groups(): Collection
    {
        return $this->groups ??= StudentGroup::forStudents(StudentProfile::query()->pluck('user_id'));
    }

    /**
     * Get the skill filter options grouped by type.
     *
     * @return array<array{type: string, label: string, skills: mixed}>
     */
    protected function skillGroups(): array
    {
        $skills = Skill::query()->orderBy('name')->get(['slug', 'name', 'type'])->groupBy('type');

        return collect(SkillType::cases())
            ->map(fn (SkillType $type) => [
                'type' => $type->value,
                'label' => $type->groupLabel(),
                'skills' => $skills->get($type->value, collect())->map->only(['slug', 'name'])->values(),
            ])
            ->filter(fn (array $group) => $group['skills']->isNotEmpty())
            ->values()
            ->all();
    }
}

<?php

namespace App\Support;

use App\Enums\AgreementStatus;
use App\Enums\ApplicationStatus;
use App\Enums\ContractRequestStatus;
use App\Enums\ContractRequestType;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\ContractRequest;
use App\Models\Membership;
use App\Models\ProjectRating;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The student tiers, and the one place that counts a student's projects.
 *
 * Tiers belong to the Student Module only: they cap how many projects a
 * student works on at once and never decide who can see whom — clients see
 * every student and students see every open posting.
 *
 * - Tier I, the default: no completed project yet, one active project at a time.
 * - Tier II, from the first genuinely completed project: up to three at once.
 *
 * "Completed" means finished through Complete project. A build ended by an
 * accepted termination is also closed through CompleteProject, so it is left
 * out here: termination, a denied MOA or a withdrawal never unlocks Tier II.
 * The count reads the project_ratings each completion writes for the whole
 * student side (the signer and their teammates) plus the agreements the
 * student signed themselves, which covers completions from before ratings
 * existed — so students who already finished a project are Tier II at once,
 * with no backfill.
 *
 * "Active" is an accepted application on a posting that is not finished
 * (ProjectStatus::isUnfinished: accepted and waiting on the MOA, signed and in
 * progress, or running an extension), held by the student or built by one of
 * their teams — the team its agreement names (agreements.student_team_id).
 * A Tier I student always builds with their team, so their teammates' builds
 * are theirs too; a Tier II student works alone (spec 2026-12-06), so their new
 * agreements name no team and a former teammate's build is not theirs.
 */
class StudentTier
{
    public const TIER_ONE = 1;

    public const TIER_TWO = 2;

    /** Active projects each tier allows at once. */
    public const MAX_ACTIVE_PROJECTS = [
        self::TIER_ONE => 1,
        self::TIER_TWO => 3,
    ];

    /**
     * The student's genuinely completed projects (terminations left out).
     */
    public static function completedProjects(User $student): int
    {
        $terminated = ContractRequest::query()
            ->select('subject_id')
            ->where('subject_type', (new Agreement)->getMorphClass())
            ->where('type', ContractRequestType::Termination)
            ->where('status', ContractRequestStatus::Accepted);

        $rated = ProjectRating::query()
            ->where('student_id', $student->id)
            ->whereNotNull('agreement_id')
            ->whereNotIn('agreement_id', $terminated)
            ->pluck('agreement_id');

        $signed = Agreement::query()
            ->where('student_id', $student->id)
            ->where('status', AgreementStatus::Completed)
            ->whereNotIn('id', $terminated)
            ->pluck('id');

        /* A rating whose agreement was deleted with an account still records finished work. */
        $orphaned = ProjectRating::query()
            ->where('student_id', $student->id)
            ->whereNull('agreement_id')
            ->count();

        return $rated->merge($signed)->unique()->count() + $orphaned;
    }

    /**
     * Tier I or Tier II.
     */
    public static function tier(User $student): int
    {
        return self::completedProjects($student) > 0 ? self::TIER_TWO : self::TIER_ONE;
    }

    /**
     * Determine if the student is Tier II: an independent developer with no
     * team section (spec 2026-12-06).
     */
    public static function isTierTwo(User $student): bool
    {
        return self::tier($student) === self::TIER_TWO;
    }

    /**
     * Which of the given students are Tier II, in a handful of queries.
     *
     * The bulk form of tier() for screens that place many students at once
     * (Recruit, AI matching): the same three counts as completedProjects(),
     * asked for every id together instead of three queries per student.
     *
     * @param  iterable<int, int>  $userIds
     * @return list<int>
     */
    public static function tierTwoIds(iterable $userIds): array
    {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $terminated = ContractRequest::query()
            ->select('subject_id')
            ->where('subject_type', (new Agreement)->getMorphClass())
            ->where('type', ContractRequestType::Termination)
            ->where('status', ContractRequestStatus::Accepted);

        /* Rated for a build that was not terminated, or for one deleted with an account. */
        $rated = ProjectRating::query()
            ->whereIn('student_id', $ids)
            ->where(fn (Builder $query) => $query
                ->whereNull('agreement_id')
                ->orWhereNotIn('agreement_id', $terminated))
            ->pluck('student_id');

        $signed = Agreement::query()
            ->whereIn('student_id', $ids)
            ->where('status', AgreementStatus::Completed)
            ->whereNotIn('id', $terminated)
            ->pluck('student_id');

        return $rated->merge($signed)->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * How many projects the student may have active at once.
     */
    public static function maxActiveProjects(User $student): int
    {
        return self::MAX_ACTIVE_PROJECTS[self::tier($student)];
    }

    /**
     * The student's active projects: theirs and their team's, each counted once.
     */
    public static function activeProjects(User $student): int
    {
        return self::buildApplications($student)
            ->distinct()
            ->count('project_id');
    }

    /**
     * The accepted applications behind the unfinished builds a student is on.
     *
     * Their own, and any built by one of their teams: the team its agreement
     * names (agreements.student_team_id), or — before an agreement exists —
     * the applicant's own team when the applicant is Tier I (User::buildTeam).
     * Read off the agreement rather than off today's roster: a Tier II student
     * still on the team they finished a project with works alone now, so a
     * former teammate's new build (whose agreement names no team) is not
     * theirs, while a build their team signed for before stays the whole
     * team's until the client completes it.
     *
     * @return Builder<Application>
     */
    public static function buildApplications(User $student): Builder
    {
        $teamIds = Membership::query()->select('team_id')->where('user_id', $student->id);

        return self::accepted()->where(fn (Builder $query) => $query
            ->where('user_id', $student->id)
            ->orWhereHas('agreements', fn (Builder $agreements) => $agreements->whereIn('student_team_id', $teamIds))
            ->orWhere(fn (Builder $unsigned) => $unsigned
                ->whereIn('user_id', self::tierOneIds(Membership::query()
                    ->whereIn('team_id', $teamIds)
                    ->where('user_id', '!=', $student->id)
                    ->pluck('user_id')))
                ->whereDoesntHave('agreements')));
    }

    /**
     * The accepted applications behind the unfinished builds a team is on.
     *
     * The team its agreement names, or — before an agreement exists — any
     * Tier I member's (StudentTier::buildApplications, from the team's side).
     *
     * @return Builder<Application>
     */
    public static function teamBuildApplications(Team $team): Builder
    {
        return self::accepted()->where(fn (Builder $query) => $query
            ->whereHas('agreements', fn (Builder $agreements) => $agreements->where('student_team_id', $team->id))
            ->orWhere(fn (Builder $unsigned) => $unsigned
                ->whereIn('user_id', self::tierOneIds($team->memberships()->pluck('user_id')))
                ->whereDoesntHave('agreements')));
    }

    /**
     * Accepted applications on postings that are not finished.
     *
     * @return Builder<Application>
     */
    protected static function accepted(): Builder
    {
        return Application::query()
            ->where('status', ApplicationStatus::Accepted)
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->unfinished());
    }

    /**
     * Which of the given students are Tier I.
     *
     * @param  iterable<int, int>  $userIds
     * @return list<int>
     */
    protected static function tierOneIds(iterable $userIds): array
    {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique();

        return $ids->diff(self::tierTwoIds($ids))->values()->all();
    }

    /**
     * Determine if the student has no active-project slot left.
     */
    public static function isAtCapacity(User $student): bool
    {
        return self::activeProjects($student) >= self::maxActiveProjects($student);
    }

    /**
     * Lock the student's account and team rows for a capacity check.
     *
     * Call inside a transaction before counting. Two acceptances for the same
     * student — or for two students on one team — then run one after the
     * other, so neither can see a slot the other is about to fill.
     */
    public static function lockFor(User $student): void
    {
        DB::table('users')->where('id', $student->id)->lockForUpdate()->get();

        DB::table('teams')
            ->whereIn('id', Membership::query()->select('team_id')->where('user_id', $student->id))
            ->lockForUpdate()
            ->get();
    }

    /**
     * The tier and slot usage, shaped for a screen.
     *
     * @return array{tier: int, label: string, active: int, max: int, atCapacity: bool}
     */
    public static function summary(User $student): array
    {
        $tier = self::tier($student);
        $active = self::activeProjects($student);
        $max = self::MAX_ACTIVE_PROJECTS[$tier];

        return [
            'tier' => $tier,
            'label' => self::label($tier),
            'active' => $active,
            'max' => $max,
            'atCapacity' => $active >= $max,
        ];
    }

    /**
     * "Tier I" or "Tier II".
     */
    public static function label(int $tier): string
    {
        return $tier === self::TIER_TWO ? 'Tier II' : 'Tier I';
    }

    /**
     * Why a student at capacity cannot take another project, in their words or a client's.
     */
    public static function refusal(User $student, bool $toThemselves = true): string
    {
        $summary = self::summary($student);

        if ($toThemselves) {
            return $summary['tier'] === self::TIER_TWO
                ? __('You have :active of :max active projects (Tier II), the most you can run at once. You can take another once one of them is completed.', $summary)
                : __('You have :active of :max active project (Tier I). Complete it to unlock Tier II and work on up to 3 projects at once.', $summary);
        }

        return $summary['tier'] === self::TIER_TWO
            ? __(':name already has :active of :max active projects (Tier II), so they cannot take another until one is completed.', ['name' => $student->name, ...$summary])
            : __(':name already has :active of :max active project (Tier I), so they cannot take another until it is completed.', ['name' => $student->name, ...$summary]);
    }
}

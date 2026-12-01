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
 * progress, or running an extension), held by the student or by anybody on
 * their team — a team builds its projects together.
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
        return Application::query()
            ->where('status', ApplicationStatus::Accepted)
            ->whereIn('user_id', self::teamSide($student))
            ->whereHas('project', fn (Builder $query) => $query->withoutTrashed()->unfinished())
            ->distinct()
            ->count('project_id');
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

    /**
     * The student and everyone on their team: the people whose projects they share.
     *
     * @return list<int>
     */
    public static function teamSide(User $student): array
    {
        return Membership::query()
            ->whereIn('team_id', Membership::query()->select('team_id')->where('user_id', $student->id))
            ->pluck('user_id')
            ->push($student->id)
            ->unique()
            ->values()
            ->all();
    }
}

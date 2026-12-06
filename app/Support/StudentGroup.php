<?php

namespace App\Support;

use App\Actions\Teams\ChooseTeamRepresentative;
use App\Enums\TeamRole;
use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * A Tier I student's team, as clients and the matchers see it (spec 2026-12-06).
 *
 * Every Tier I student is a team, alone or with up to three others. Clients
 * find, rank and invite the group once, under its name (the team's name),
 * with one Group Description and the Group Skills of every Tier I member
 * combined — deduplicated, never capped at the 20 one student may list.
 *
 * The group is represented by its Project Manager (the team's owner), the
 * same account that signs the MOA and the addendum, so invitations, messages,
 * agreements and billing keep running through one user id. On an older mixed
 * team whose Project Manager has already reached Tier II, the Tier I member
 * ChooseTeamRepresentative ranks highest stands in, so the rest of the group
 * never loses its lead.
 *
 * Tier II students work alone (StudentTier): they are never part of a group,
 * even on a team they still belong to for the history it holds.
 */
final class StudentGroup
{
    /**
     * @param  EloquentCollection<int, User>  $members  The Tier I members, the representative first.
     */
    public function __construct(
        public readonly Team $team,
        public readonly User $representative,
        public readonly EloquentCollection $members,
    ) {}

    /**
     * The group a student belongs to, or null for a Tier II student or a non-student.
     */
    public static function for(User $student): ?self
    {
        return self::forStudents([$student->id])->get($student->id);
    }

    /**
     * The groups of the given students, keyed by each student's user id.
     *
     * Members and representatives alike are keys; a Tier II student, a
     * non-student and a student without a team are simply absent. Built in a
     * fixed number of queries, so a screen can place every student at once.
     *
     * @param  iterable<int, int>  $userIds
     * @return Collection<int, self>
     */
    public static function forStudents(iterable $userIds): Collection
    {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        /* Each student's one team: the first membership they hold (User::studentTeam). */
        $teamIds = Membership::query()
            ->whereIn('user_id', $ids)
            ->orderBy('id')
            ->get(['user_id', 'team_id'])
            ->unique('user_id')
            ->pluck('team_id')
            ->unique()
            ->values();

        $teams = Team::query()
            ->whereIn('id', $teamIds)
            ->with(['members' => fn ($members) => $members
                ->orderBy('team_members.id')
                ->with(['studentProfile.skills', 'studentProfile.school'])])
            ->get();

        $students = $teams->flatMap(fn (Team $team) => $team->members)
            ->filter(fn (User $member): bool => $member->role === UserRole::Student);

        $tierTwo = array_flip(StudentTier::tierTwoIds($students->pluck('id')));

        $groups = collect();

        foreach ($teams as $team) {
            $tierOne = $team->members
                ->filter(fn (User $member): bool => $member->role === UserRole::Student && ! isset($tierTwo[$member->id]))
                ->values();

            if ($tierOne->isEmpty()) {
                continue;
            }

            $representative = self::representativeOf($team, $tierOne);

            $members = new EloquentCollection(
                $tierOne
                    ->sortBy(fn (User $member): int => $member->is($representative) ? 0 : 1)
                    ->values()
                    ->all(),
            );

            $group = new self($team, $representative, $members);

            foreach ($members as $member) {
                $groups->put($member->id, $group);
            }
        }

        return $groups->only($ids->all());
    }

    /**
     * The Tier I students listed only through their group's representative.
     *
     * Recruit and every matcher show a multi-member Tier I team once, so its
     * other members never appear as cards of their own beside it.
     *
     * @return list<int>
     */
    public static function hiddenMemberIds(): array
    {
        $students = User::query()->where('role', UserRole::Student)->pluck('id');

        return self::forStudents($students)
            ->filter(fn (self $group, int $userId): bool => $group->representative->id !== $userId)
            ->keys()
            ->values()
            ->all();
    }

    /**
     * Present profiles to the matchers: one candidate per group.
     *
     * A Tier I group's other members are left out, and the representative's
     * profile carries the group, whose combined skills stand in for theirs
     * (StudentProfile::representGroup). Tier II students pass through as
     * themselves. Nothing is saved: the skills are swapped in memory only.
     *
     * @param  EloquentCollection<int, StudentProfile>  $profiles
     * @param  Collection<int, self>|null  $groups  Already placed, to save the queries.
     * @return EloquentCollection<int, StudentProfile>
     */
    public static function asCandidates(EloquentCollection $profiles, ?Collection $groups = null): EloquentCollection
    {
        $groups ??= self::forStudents($profiles->pluck('user_id'));

        return $profiles
            ->reject(fn (StudentProfile $profile): bool => ($group = $groups->get($profile->user_id)) !== null
                && $group->representative->id !== $profile->user_id)
            ->each(function (StudentProfile $profile) use ($groups): void {
                $group = $groups->get($profile->user_id);

                if ($group !== null) {
                    $profile->representGroup($group);
                }
            })
            ->values();
    }

    /**
     * The Group Name: the team's own name, which its Project Manager edits.
     */
    public function name(): string
    {
        return $this->team->name;
    }

    /**
     * The Group Name as the matching model may read it, or null.
     *
     * Withheld while it still carries a member's own name — every account
     * starts with a team called "Ana Lim's Team" — because no person's name
     * is ever sent to the model (GeminiRecommendationService::describe). A
     * name the team chose, such as "Byte Builders", goes as it is.
     */
    public function nameForModel(): ?string
    {
        $name = mb_strtolower($this->name());

        foreach ($this->members as $member) {
            $words = array_filter([$member->name, $member->first_name, $member->last_name], fn (?string $word): bool => filled($word));

            foreach ($words as $word) {
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower(trim($word)), '/').'(?![\p{L}\p{N}])/u', $name) === 1) {
                    return null;
                }
            }
        }

        return $this->name();
    }

    /**
     * The Group Description, or the representative's own Description while
     * the team has not written one, so no card or profile is left empty.
     */
    public function description(): ?string
    {
        $own = trim((string) $this->team->description);

        return $own !== '' ? $own : $this->representative->studentProfile?->biography;
    }

    /**
     * The Group Skills: every Tier I member's skills, each once.
     *
     * Matched without regard to case, so "PHP" and "php" are one skill, and
     * never capped — the 20-skill limit is one student's, and a team of four
     * can legitimately list more.
     *
     * @return EloquentCollection<int, Skill>
     */
    public function skills(): EloquentCollection
    {
        return new EloquentCollection(
            $this->members
                ->flatMap(fn (User $member) => $member->studentProfile?->skills ?? collect())
                ->unique(fn (Skill $skill): string => mb_strtolower(trim($skill->name)))
                ->sortBy(fn (Skill $skill): string => mb_strtolower($skill->name))
                ->values()
                ->all(),
        );
    }

    /**
     * The schools the members study at, each once.
     *
     * @return list<string>
     */
    public function schools(): array
    {
        return $this->members
            ->map(fn (User $member): ?string => $member->studentProfile?->school?->name)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Whether a client's search words name this group: its name, any Group
     * Skill, or a member's school.
     */
    public function matchesSearch(string $search): bool
    {
        $needle = mb_strtolower(trim($search));

        if ($needle === '') {
            return false;
        }

        return collect([$this->name()])
            ->merge($this->skills()->pluck('name'))
            ->merge($this->schools())
            ->contains(fn (string $haystack): bool => str_contains(mb_strtolower($haystack), $needle));
    }

    /**
     * The group, shaped for a screen.
     *
     * @return array{teamId: int, teamSlug: string, name: string, description: string|null, hasOwnDescription: bool, skills: list<string>, memberCount: int, schools: list<string>, representativeId: int, members: list<array{id: int, name: string, avatarUrl: string|null, role: string, isRepresentative: bool}>}
     */
    public function toArray(): array
    {
        return [
            'teamId' => $this->team->id,
            'teamSlug' => $this->team->slug,
            'name' => $this->name(),
            'description' => $this->description(),
            'hasOwnDescription' => trim((string) $this->team->description) !== '',
            'skills' => $this->skills()->pluck('name')->values()->all(),
            'memberCount' => $this->members->count(),
            'schools' => $this->schools(),
            'representativeId' => $this->representative->id,
            'members' => $this->members
                ->map(fn (User $member): array => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'avatarUrl' => $member->avatarUrl(),
                    'role' => $member->getRelation('pivot') instanceof Membership
                        ? $member->getRelation('pivot')->jobTitle()
                        : __('Unassigned'),
                    'isRepresentative' => $member->is($this->representative),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Who stands for the group: the Project Manager while they are Tier I,
     * otherwise the Tier I member the representative ranking puts first.
     *
     * @param  Collection<int, User>  $tierOne
     */
    private static function representativeOf(Team $team, Collection $tierOne): User
    {
        $owner = $tierOne->first(fn (User $member): bool => $member->getRelation('pivot') instanceof Membership
            && $member->getRelation('pivot')->role === TeamRole::Owner);

        if ($owner !== null) {
            return $owner;
        }

        $excluded = $team->members
            ->reject(fn (User $member): bool => $tierOne->contains(fn (User $kept): bool => $kept->is($member)))
            ->pluck('id')
            ->all();

        $chosen = app(ChooseTeamRepresentative::class)->handle($team, $excluded);

        return $tierOne->first(fn (User $member): bool => $chosen !== null && $member->id === $chosen->user_id)
            ?? $tierOne->first();
    }
}

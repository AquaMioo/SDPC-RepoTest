<?php

namespace App\Actions\Teams;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finding the student an Add Teammates row means (spec 2026-12-04).
 *
 * A row's "Username or Email" is either an email address or a username. SDPC
 * has no separate username column, so a username is how other students know
 * the account: its full name, or the part of its school email before the @
 * ("juan.delacruz" for juan.delacruz@school.edu.ph). Both are matched whole,
 * ignoring case. Suggestions are matched more loosely — any part of the name,
 * or the start of that email username — and never show anybody's email
 * address: the screen shows the name, picture and course to tell people apart.
 */
class LookUpStudents
{
    /** Suggestions shown under a row at most. */
    public const SUGGESTION_LIMIT = 6;

    /** Characters typed before anything is suggested. */
    public const MINIMUM_QUERY = 2;

    /**
     * The student accounts a typed username matches exactly.
     *
     * @return Collection<int, User>
     */
    public function byUsername(string $username): Collection
    {
        $username = mb_strtolower(trim($username));

        if ($username === '') {
            return collect();
        }

        return $this->students()
            ->where(fn (Builder $match) => $match
                ->whereRaw('LOWER(name) = ?', [$username])
                ->orWhereRaw($this->emailUsername().' = ?', [$username]))
            ->get();
    }

    /**
     * The students to suggest for what the Project Manager is typing.
     *
     * Leaves out the Project Manager, everybody already on the team and anybody
     * with an invitation to it still waiting — none of them can be invited.
     *
     * @return list<array{id: int, name: string, avatarUrl: string|null, detail: string|null}>
     */
    public function suggestions(Team $team, User $inviter, string $typed): array
    {
        $typed = mb_strtolower(trim($typed));

        if (mb_strlen($typed) < self::MINIMUM_QUERY) {
            return [];
        }

        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $typed);
        $invited = TeamInvitation::query()
            ->where('team_id', $team->id)
            ->whereNull('accepted_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('email')
            ->map(fn (string $email): string => mb_strtolower($email))
            ->all();

        return $this->students()
            ->whereKeyNot($inviter->id)
            ->whereDoesntHave('teams', fn (Builder $teams) => $teams->whereKey($team->id))
            ->where(fn (Builder $match) => $match
                ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ["%{$like}%"])
                ->orWhereRaw($this->emailUsername()." LIKE ? ESCAPE '!'", ["{$like}%"])
                ->orWhereRaw('LOWER(email) = ?', [$typed]))
            ->with('studentProfile.course', 'studentProfile.school')
            ->orderBy('name')
            ->limit(self::SUGGESTION_LIMIT + count($invited))
            ->get()
            ->reject(fn (User $student): bool => in_array(mb_strtolower($student->email), $invited, true))
            ->take(self::SUGGESTION_LIMIT)
            ->map(fn (User $student): array => [
                'id' => $student->id,
                'name' => $student->name,
                'avatarUrl' => $student->avatarUrl(),
                'detail' => collect([
                    $student->studentProfile?->course?->abbreviation ?? $student->studentProfile?->course?->name,
                    $student->studentProfile?->school?->name,
                ])->filter()->join(' · ') ?: null,
            ])
            ->values()
            ->all();
    }

    /**
     * Student accounts that can still be invited at all.
     *
     * @return Builder<User>
     */
    protected function students(): Builder
    {
        return User::query()
            ->where('role', UserRole::Student)
            ->where('status', '!=', UserStatus::Deactivated);
    }

    /**
     * The school email's part before the @, lowercased, in SQL both SQLite and MySQL read.
     */
    protected function emailUsername(): string
    {
        return "LOWER(SUBSTR(email, 1, INSTR(email, '@') - 1))";
    }
}

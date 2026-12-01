<?php

namespace App\Actions\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Hand a team to the next member when its leader goes.
 *
 * The leader does not keep the team for ever. When they leave it, are voted
 * out of it, or delete their account, the team passes to the member the
 * representative hierarchy picks (ChooseTeamRepresentative, since
 * 2026-12-02): the highest of Project Manager, Programmer, Quality Assurance
 * Specialist and System Analyst, or — when nobody left has a role — the
 * first one invited. Somebody who has already gone is not on the roster, so
 * they are never picked.
 *
 * The successor takes everything the leader had: the owner role, which
 * carries every team permission (renaming, inviting, assigning roles), and the
 * Project Manager role when the leader held it. The team itself — its name,
 * slug, chats and any build it is on — stays exactly as it was; no new team is
 * created. Agreements are untouched: agreements.student_id stays the student
 * who signed, as with TransferProjectManager.
 *
 * Call it BEFORE taking the departing member's row away. It only moves the
 * leadership; removing the person is the caller's job.
 */
class PassTeamLeadership
{
    public function __construct(private readonly ChooseTeamRepresentative $chooseTeamRepresentative) {}

    /**
     * @return User|null The new leader, or null when nothing moved: the departing member did not lead the team, or nobody else is on it.
     */
    public function handle(Team $team, User $departing): ?User
    {
        return DB::transaction(function () use ($team, $departing): ?User {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $leader = Membership::query()
                ->where('team_id', $team->id)
                ->where('user_id', $departing->id)
                ->lockForUpdate()
                ->first();

            if ($leader === null || $leader->role !== TeamRole::Owner) {
                return null;
            }

            $successor = $this->chooseTeamRepresentative->handle($team, [$departing->id]);

            if ($successor === null) {
                return null;
            }

            $this->promote($team, $successor);

            return User::query()->findOrFail($successor->user_id);
        });
    }

    /**
     * Make one member the team's leader: the owner, and its Project Manager.
     *
     * Whoever led before steps down to a member with no role, and the
     * Project Manager role moves with the lead when the old leader held it or
     * nobody does. Nothing happens when the member already leads the team.
     * Run inside the caller's transaction, with the team locked.
     */
    public function promote(Team $team, Membership $successor): void
    {
        if ($successor->role === TeamRole::Owner) {
            return;
        }

        /** @var Collection<int, Membership> $leaders */
        $leaders = Membership::query()
            ->where('team_id', $team->id)
            ->where('role', TeamRole::Owner->value)
            ->whereKeyNot($successor->id)
            ->lockForUpdate()
            ->get();

        $leaderWasProjectManager = $leaders->contains(fn (Membership $leader): bool => $leader->team_role === StudentTeamRole::ProjectManager);

        /* Cleared first, so the unique (team_id, team_role) index never sees two Project Managers. */
        $leaders->each(fn (Membership $leader) => $leader->update([
            'role' => TeamRole::Member,
            'team_role' => $leader->team_role === StudentTeamRole::ProjectManager ? null : $leader->team_role,
        ]));

        $projectManagerIsFree = ! Membership::query()
            ->where('team_id', $team->id)
            ->whereKeyNot($successor->id)
            ->where('team_role', StudentTeamRole::ProjectManager->value)
            ->exists();

        $successor->update([
            'role' => TeamRole::Owner,
            'team_role' => $leaderWasProjectManager || $projectManagerIsFree
                ? StudentTeamRole::ProjectManager
                : $successor->team_role,
        ]);
    }
}

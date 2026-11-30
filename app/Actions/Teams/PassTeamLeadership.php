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
 * out of it, or delete their account, the team passes to the member who joined
 * it first after them, and from that one to the next, in the order people came
 * aboard (team_members.id — the order the Team page lists them in). Somebody
 * who has already gone is not on the roster, so they are never picked.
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
    /**
     * @return User|null The new leader, or null when nothing moved: the departing member did not lead the team, or nobody else is on it.
     */
    public function handle(Team $team, User $departing): ?User
    {
        return DB::transaction(function () use ($team, $departing): ?User {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            /** @var Collection<int, Membership> $memberships */
            $memberships = Membership::query()
                ->where('team_id', $team->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $leader = $memberships->firstWhere('user_id', $departing->id);

            if ($leader === null || $leader->role !== TeamRole::Owner) {
                return null;
            }

            /* The earliest to join of everybody still here. */
            $successor = $memberships->first(fn (Membership $membership): bool => $membership->user_id !== $departing->id);

            if ($successor === null) {
                return null;
            }

            $wasProjectManager = $leader->team_role === StudentTeamRole::ProjectManager;

            /* Cleared first, so the unique (team_id, team_role) index never sees two Project Managers. */
            $leader->update(['role' => TeamRole::Member, 'team_role' => null]);

            $successor->update([
                'role' => TeamRole::Owner,
                'team_role' => $wasProjectManager ? StudentTeamRole::ProjectManager : $successor->team_role,
            ]);

            return User::query()->findOrFail($successor->user_id);
        });
    }
}

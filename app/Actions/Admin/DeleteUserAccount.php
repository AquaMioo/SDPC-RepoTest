<?php

namespace App\Actions\Admin;

use App\Actions\Teams\PassTeamLeadership;
use App\Enums\TeamRole;
use App\Models\Conversation;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\RemovalVoteStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Permanently remove a student or client account — on an administrator's
 * word, or the account's own from Settings.
 *
 * The account row goes, and with it everything the database hangs off it
 * (profiles, applications, memberships, notifications, sessions, and the
 * agreements it signed, completed ones included). So does the team the
 * account owns when nobody else is on it: a client's business — with its
 * postings, their agreements and business profile — or a student's own team.
 *
 * A team other people still sit on is left to them, and handed to the
 * remaining member with the highest role, else the first invited
 * (PassTeamLeadership), so it is never left without a leader. The account's threads stop being that team's group chat, the same
 * as when somebody leaves it.
 *
 * Teams are soft-deleted elsewhere; here they are force-deleted, because
 * "delete this account" has to mean the data is gone, not hidden.
 */
class DeleteUserAccount
{
    public function __construct(private readonly PassTeamLeadership $passTeamLeadership) {}

    public function handle(User $user): void
    {
        $avatar = $user->avatar_path;

        DB::transaction(function () use ($user): void {
            /* A vote on removing them ends with the account; the other members' bell rows say so. */
            foreach ($user->teams()->get() as $team) {
                RemovalVoteStarted::conclude($team, $user, RemovalVoteStarted::LEFT);
            }

            $ownedTeams = Team::withTrashed()
                ->whereIn('id', $user->teamMemberships()
                    ->where('role', TeamRole::Owner->value)
                    ->select('team_id'))
                ->get();

            foreach ($ownedTeams as $team) {
                $othersOnIt = $team->memberships()->where('user_id', '!=', $user->id)->exists();

                if (! $othersOnIt) {
                    $team->forceDelete();

                    continue;
                }

                $this->passTeamLeadership->handle($team, $user);
                Conversation::releaseFromTeam($user, $team);
            }

            $user->delete();
        });

        if ($avatar !== null) {
            Storage::disk('public')->delete($avatar);
        }
    }
}

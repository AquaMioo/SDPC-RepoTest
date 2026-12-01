<?php

namespace App\Actions\Teams;

use App\Models\Membership;
use App\Models\Team;
use App\Models\TeamInvitation;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pick who represents a team next, when its representative goes.
 *
 * The hierarchy (spec 2026-12-02), highest first: Project Manager,
 * Programmer, Quality Assurance Specialist, System Analyst
 * (StudentTeamRole::representativeRank). A member with any of those roles
 * comes before a member with none. When every eligible member is Unassigned,
 * the first one invited wins: the time of the invitation that brought them in
 * (team_invitations.created_at), or of the membership itself for a teammate
 * the Project Manager added directly in a batch, who had no invitation.
 *
 * Only people still on the team are considered, so somebody who already left
 * or was removed can never be picked. Used both when a leader leaves before a
 * project (PassTeamLeadership) and when the client grants a representative
 * appeal during one (DecideRepresentativeAppeal).
 */
class ChooseTeamRepresentative
{
    /**
     * The membership of the member who should represent the team next.
     *
     * @param  list<int>  $excludedUserIds  The departing representative, and anybody else who may not be picked.
     */
    public function handle(Team $team, array $excludedUserIds = []): ?Membership
    {
        /** @var Collection<int, Membership> $eligible */
        $eligible = Membership::query()
            ->where('team_id', $team->id)
            ->whereNotIn('user_id', $excludedUserIds)
            ->with('user')
            ->orderBy('id')
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user !== null)
            ->values();

        if ($eligible->isEmpty()) {
            return null;
        }

        $withRole = $eligible->filter(fn (Membership $membership): bool => $membership->team_role !== null);

        if ($withRole->isNotEmpty()) {
            return $withRole
                ->sortBy(fn (Membership $membership): int => $membership->team_role->representativeRank())
                ->first();
        }

        $invitedAt = $eligible->mapWithKeys(fn (Membership $membership): array => [
            $membership->id => $this->invitedAt($team, $membership)->getTimestamp(),
        ]);

        return $eligible
            ->sort(fn (Membership $a, Membership $b): int => [$invitedAt[$a->id], $a->id] <=> [$invitedAt[$b->id], $b->id])
            ->first();
    }

    /**
     * When the member was invited onto the team.
     *
     * The invitation they accepted, when there is one; a member the Project
     * Manager added directly has none, so their seat's own time stands in.
     */
    protected function invitedAt(Team $team, Membership $membership): CarbonInterface
    {
        $invitation = TeamInvitation::query()
            ->where('team_id', $team->id)
            ->whereNotNull('accepted_at')
            ->whereRaw('lower(email) = ?', [mb_strtolower($membership->user->email)])
            ->latest('accepted_at')
            ->first(['created_at']);

        return $invitation?->created_at
            ?? $membership->created_at
            ?? Carbon::createFromTimestamp(0);
    }
}

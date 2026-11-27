<?php

namespace App\Actions\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hand the Project Manager role, and the team with it, to another member.
 *
 * The Project Manager is the team's owner: TeamRole::Owner carries every
 * team permission (renaming, inviting, assigning roles, removing members).
 * So a transfer moves both columns at once, inside one locked transaction:
 *
 * - the new Project Manager becomes team_role project_manager and role owner;
 * - the former one becomes a member, with the role the new one held (a swap),
 *   or the free role they picked in the confirmation dialog, or none.
 *
 * Nothing about any agreement changes. Contracts keep the student who signed
 * them (agreements.student_id, the MOA's Contract Administrator as signed),
 * and every screen and policy finds the rest of the student side through team
 * membership rather than ownership (Agreement::studentSide), so the former
 * Project Manager, the new one and every teammate keep working on each build.
 * Both stay on the same team, so {current_team} URLs do not change either.
 */
class TransferProjectManager
{
    /**
     * Transfer the role.
     *
     * @param  StudentTeamRole|null  $formerRole  The role the outgoing Project Manager takes; null swaps with the new one's.
     */
    public function handle(Team $team, User $from, User $to, ?StudentTeamRole $formerRole = null, bool $swap = true): void
    {
        DB::transaction(function () use ($team, $from, $to, $formerRole, $swap): void {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            /** @var Collection<int, Membership> $memberships */
            $memberships = Membership::query()
                ->where('team_id', $team->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            $current = $memberships->get($from->id);
            $target = $memberships->get($to->id);

            if ($current === null || $current->team_role !== StudentTeamRole::ProjectManager) {
                throw ValidationException::withMessages(['user_id' => __('Only the Project Manager can hand the role on.')]);
            }

            if ($target === null || $target->is($current)) {
                throw ValidationException::withMessages(['user_id' => __('Choose another member of this team.')]);
            }

            $next = $formerRole ?? ($swap ? $target->team_role : null);

            if ($next === StudentTeamRole::ProjectManager) {
                throw ValidationException::withMessages(['former_role' => __('There is one Project Manager per team.')]);
            }

            $heldByOthers = $memberships
                ->reject(fn (Membership $membership): bool => $membership->is($current) || $membership->is($target))
                ->pluck('team_role')
                ->filter()
                ->map(fn (StudentTeamRole $role): string => $role->value)
                ->merge($team->invitations()
                    ->whereNull('accepted_at')
                    ->whereNotNull('team_role')
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                    ->pluck('team_role')
                    ->map(fn (StudentTeamRole|string $role): string => $role instanceof StudentTeamRole ? $role->value : $role));

            if ($next !== null && $heldByOthers->contains($next->value)) {
                throw ValidationException::withMessages(['former_role' => __('Another member already holds :role.', ['role' => $next->label()])]);
            }

            /* Clear first, so the unique (team_id, team_role) index never sees two holders mid-swap. */
            $current->update(['team_role' => null, 'role' => TeamRole::Member]);
            $target->update(['team_role' => StudentTeamRole::ProjectManager, 'role' => TeamRole::Owner]);
            $current->update(['team_role' => $next]);
        });
    }
}

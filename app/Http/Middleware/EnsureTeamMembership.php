<?php

namespace App\Http\Middleware;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\RemovedFromTeam;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamMembership
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $minimumRole = null): Response
    {
        [$user, $team] = [$request->user(), $this->team($request)];

        if ($user && $team && ! $user->belongsToTeam($team) && $this->wasRemovedFrom($user, $team) && ! $request->expectsJson()) {
            return $this->toTeamPage();
        }

        abort_if(! $user || ! $team || ! $user->belongsToTeam($team), 403);

        $this->ensureTeamMemberHasRequiredRole($user, $team, $minimumRole);

        if ($request->route('current_team') && ! $user->isCurrentTeam($team)) {
            $user->switchTeam($team);
        }

        return $next($request);
    }

    /**
     * Whether the user was voted off this team (RemovedFromTeam in their bell).
     *
     * A removed student's open pages still point at the old team, so their
     * next click used to land on a raw 403. Since 2026-12-02 it lands on the
     * Team page, which shows the team they are on now, with the message.
     */
    protected function wasRemovedFrom(User $user, Team $team): bool
    {
        return $user->notifications()
            ->where('type', RemovedFromTeam::class)
            ->get(['data'])
            ->contains(fn (DatabaseNotification $notification): bool => (int) ($notification->data['team_id'] ?? 0) === $team->id);
    }

    /**
     * Send a removed member to their Team page, saying why.
     */
    protected function toTeamPage(): Response
    {
        Inertia::flash('toast', ['type' => 'warning', 'message' => RemovedFromTeam::message(), 'id' => 'team-removed']);

        return redirect()->route('teams.index');
    }

    /**
     * Ensure the given user has at least the given role, if applicable.
     */
    protected function ensureTeamMemberHasRequiredRole(User $user, Team $team, ?string $minimumRole): void
    {
        if ($minimumRole === null) {
            return;
        }

        $role = $user->teamRole($team);

        $requiredRole = TeamRole::tryFrom($minimumRole);

        abort_if(
            $requiredRole === null ||
            $role === null ||
            ! $role->isAtLeast($requiredRole),
            403,
        );
    }

    /**
     * Get the team associated with the request.
     */
    protected function team(Request $request): ?Team
    {
        $team = $request->route('current_team') ?? $request->route('team');

        if (is_string($team)) {
            $team = Team::where('slug', $team)->first();
        }

        return $team;
    }
}

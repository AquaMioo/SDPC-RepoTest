<?php

namespace App\Http\Middleware;

use App\Support\StudentTier;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keep Tier II students out of team management (spec 2026-12-06).
 *
 * A Tier II student works as an independent developer: no Team page, no
 * creating, inviting, removing or handing over the Project Manager role. They
 * keep the team record they were on — {current_team} routing and the history
 * of past projects both read it — so only these routes are closed, never the
 * team itself. Clients and Tier I students pass straight through.
 *
 * A page visit lands on the student dashboard with a toast saying why; a JSON
 * or form request gets a 403, since nothing on screen offers it to them.
 */
class EnsureStudentCanManageTeam
{
    /**
     * Said wherever a Tier II student is turned away from team management.
     */
    public const MESSAGE = 'You are Tier II, so you work as an independent developer and have no team to manage.';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isStudent() || ! StudentTier::isTierTwo($user)) {
            return $next($request);
        }

        abort_if($request->expectsJson() || ! $request->isMethod('GET'), Response::HTTP_FORBIDDEN, self::MESSAGE);

        Inertia::flash('toast', ['type' => 'info', 'message' => __(self::MESSAGE), 'id' => 'tier-two-team']);

        return redirect()->route('dashboard', ['current_team' => $user->currentTeam]);
    }
}
